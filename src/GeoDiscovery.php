<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

/** Bounded discovery using the official user search, never a follower ceiling.
 * Search is a hint. Only a verified immutable ID and public profile location
 * can assign a country. Keep cursors, not raw search results or locations.
 */
final class GeoDiscovery
{
    private const FIRST=1167609600; // 2007-01-01 UTC
    private const DAY=86400;
    private const PAGE=100;

    public function __construct(private readonly Database $db,private readonly GitHubApi $api) {}

    public static function terms():array
    {
        $names=array_filter(Country::names(),static fn($code)=>preg_match('/^[A-Z]{2}$/D',(string)$code)===1&&$code!=='ZZ',ARRAY_FILTER_USE_KEY);
        // Include local spellings and selected unambiguous city/subdivision hints.
        // All ISO territories remain eligible, irrespective of user count.
        $aliases=Country::searchAliases();
        $terms=[];
        foreach($names as $code=>$name){
            $terms[]=[$code,$name];
            if(isset($aliases[$code]))foreach($aliases[$code] as $alias)$terms[]=[$code,$alias];
        }
        $unique=[];
        foreach($terms as $pair)$unique[$pair[0].':'.mb_strtolower($pair[1])]=$pair;
        // Alternate country names with aliases, instead of letting large
        // alias lists delay the first pass through all countries.
        $byCountry=[];
        foreach($unique as $pair)$byCountry[$pair[0]][]=$pair;
        $terms=[];
        for($i=0;;$i++){
            $added=false;
            foreach($byCountry as $list)if(isset($list[$i])){$terms[]=$list[$i];$added=true;}
            if(!$added)break;
        }
        return $terms;
    }

    public static function initial(int $now):array
    {
        $hi=$now-1;
        return ['hi'=>$hi,'lo'=>max(self::FIRST,$hi-30*self::DAY+1),'page'=>1,'done_until'=>0,'retry'=>0];
    }

    public static function requestPath(string $term,array $range):string
    {
        $from=gmdate('Y-m-d\TH:i:s',$range['lo']).'+00:00';
        $to=gmdate('Y-m-d\TH:i:s',$range['hi']).'+00:00';
        return 'search/users?'.http_build_query([
            'q'=>'type:user location:"'.str_replace('"','',$term).'" created:'.$from.'..'.$to,
            'sort'=>'joined','order'=>'asc','per_page'=>self::PAGE,'page'=>$range['page']
        ],'','&',PHP_QUERY_RFC3986);
    }

    /** Never move a cursor past a failed/incomplete response. Split a range
     * before hitting the API's 1,000-result ceiling, including sub-day ranges.
     */
    public static function advance(array $range,int $count,int $received,int $now):array
    {
        $width=$range['hi']-$range['lo']+1;
        if($count>1000&&$width>1){
            $range['lo']=$range['hi']-max(1,intdiv($width,2))+1;
            $range['page']=1;
            return $range;
        }
        if($count>1000&&$range['page']===1){
            // An indivisible second is explicitly recorded as saturated,
            // never described as exhaustive coverage.
            $range['saturated']=($range['saturated']??0)+1;
        }
        if($range['page']<10&&$range['page']*self::PAGE<min($count,1000)&&$received===self::PAGE){
            ++$range['page'];return $range;
        }
        $next=$range['lo']-1;
        if($next<self::FIRST){
            $range['done_until']=$now;
            $range['retry']=$now+90*self::DAY;
            return $range;
        }
        $width=$count<100?min(366*self::DAY,$width*2):$width;
        $range['hi']=$next;$range['lo']=max(self::FIRST,$next-$width+1);
        $range['page']=1;$range['retry']=0;
        return $range;
    }

    public static function createTable(Database $db):void
    {
        $db->pdo->exec("CREATE TABLE IF NOT EXISTS geo_verified (
            actor_id INTEGER PRIMARY KEY REFERENCES actors(id) ON DELETE CASCADE,
            login TEXT NOT NULL,country TEXT NOT NULL,checked_at TEXT NOT NULL,node_id TEXT NOT NULL
        )");
    }

    /** Apply only newer independently verified identity/location fields. */
    public static function apply(Database $db,string $schema='main'):int
    {
        if(!in_array($schema,['main','incoming'],true))throw new RuntimeException('Invalid geo schema');
        $pdo=$db->pdo;
        $sql="UPDATE main.actors SET login=g.login,country=g.country,profile_at=g.checked_at FROM $schema.geo_verified g
            WHERE main.actors.id=g.actor_id AND (main.actors.profile_at IS NULL OR main.actors.profile_at<=g.checked_at)
            AND NOT EXISTS (SELECT 1 FROM main.suppressed s WHERE s.id=g.actor_id)";
        $n=$pdo->exec($sql);
        $pdo->exec("INSERT INTO main.actor_nodes(actor_id,node_id,resolve_required)
            SELECT g.actor_id,g.node_id,0 FROM $schema.geo_verified g JOIN main.actors a ON a.id=g.actor_id
            WHERE a.profile_at=g.checked_at AND a.login=g.login
            ON CONFLICT(actor_id) DO UPDATE SET node_id=excluded.node_id,resolve_required=0");
        return $n;
    }

    private function verify(array $items,int $deadline):array
    {
        $expected=[];$nodes=[];
        foreach($items as $u){
            $id=$u['id']??null;$node=$u['node_id']??null;
            if(($u['type']??'')!=='User'||!is_int($id)||$id<1||!is_string($node)||$node===''||strlen($node)>512)continue;
            if(isset($expected[$id]))continue;
            $expected[$id]=$node;$nodes[]=$node;
        }
        $verified=[];
        foreach(array_chunk($nodes,64) as $batch){
            if(time()>=$deadline)throw new RuntimeException('Geo verification deadline');
            $result=$this->api->github('graphql',['query'=>'query{nodes(ids:'.json_encode($batch,JSON_THROW_ON_ERROR).'){... on User{databaseId id login location}} rateLimit{remaining resetAt}}']);
            if(isset($result['_retry_at']))throw new RateLimit((int)$result['_retry_at']);
            $badIndexes=[];
            foreach($result['errors']??[] as $err){
                $path=$err['path']??[];
                if(($err['type']??'')==='RATE_LIMITED')throw new RateLimit(time()+60);
                if(($err['type']??'')==='FORBIDDEN'&&!$path)throw new RuntimeException('Geo verification permission error');
                if(($err['type']??'')!=='NOT_FOUND')throw new RuntimeException('Transient geo verification field error');
                if(($path[0]??null)==='nodes'&&is_int($path[1]??null))$badIndexes[$path[1]]=true;
            }
            if(!is_array($result['data']['nodes']??null)||count($result['data']['nodes'])!==count($batch))throw new RuntimeException('Incomplete geo verification');
            foreach($result['data']['nodes'] as $i=>$u){
                if(isset($badIndexes[$i])||!is_array($u))continue;
                $id=$u['databaseId']??null;$node=$u['id']??null;$login=$u['login']??null;
                if(!is_int($id)||!isset($expected[$id])||!is_string($node)||$node===''||strlen($node)>512||
                    !is_string($login)||!preg_match('/^[A-Za-z0-9_-]+(?:\[bot\])?$/D',$login)||!array_key_exists('location',$u)||
                    (!is_string($u['location'])&&$u['location']!==null))continue;
                $verified[$id]=[$login,Country::resolve($u['location']),$node];
            }
            if(isset($result['data']['rateLimit']['remaining'])&&$result['data']['rateLimit']['remaining']<5)
                throw new RateLimit(max(time()+60,(int)strtotime($result['data']['rateLimit']['resetAt']??'')+1));
        }
        return $verified;
    }

    public function run(int $seconds,int $requests=48):array
    {
        $start=microtime(true);$deadline=time()+max(0,$seconds);
        $stats=['requests'=>0,'candidates'=>0,'verified'=>0,'resolved'=>0,'unresolved'=>0,'splits'=>0,'incomplete'=>0,'saturated'=>0];
        $terms=self::terms();
        $state=json_decode($this->db->meta('geo_state','{}'),true)?:[];
        $cursor=(int)($state['cursor']??0);
        $ranges=$state['ranges']??[];
        $now=time();
        if((int)$this->db->meta('search_retry_at','0')>$now||(int)$this->db->meta('graphql_retry_at','0')>$now)return $stats;
        self::createTable($this->db);
        $pdo=$this->db->pdo;
        $nextRequest=0.0;$skipped=0;
        try{
            while($stats['requests']<$requests&&time()+3<$deadline&&$skipped<count($terms)){
                [$country,$term]=$terms[$cursor%count($terms)];
                ++$cursor;
                $key=$country.':'.$term;
                $range=$ranges[$key]??self::initial(time());
                if(($range['retry']??0)>time()){++$skipped;continue;}
                if(!empty($range['done_until']))$range=self::initial(time());
                $skipped=0;
                if($nextRequest>microtime(true))usleep((int)(($nextRequest-microtime(true))*1000000));
                $nextRequest=microtime(true)+2.5; // below 30 authenticated search requests/minute
                ++$stats['requests'];
                try{
                    $r=$this->api->github(self::requestPath($term,$range));
                    if(!is_int($r['total_count']??null)||$r['total_count']<0||($r['incomplete_results']??true)!==false||!is_array($r['items']??null)){
                        ++$stats['incomplete'];$range['retry']=time()+900;$ranges[$key]=$range;continue;
                    }
                    $count=$r['total_count'];
                    if($count>1000&&$range['hi']>$range['lo']){
                        ++$stats['splits'];$ranges[$key]=self::advance($range,$count,count($r['items']),time());continue;
                    }
                    $stats['candidates']+=count($r['items']);
                    // If a transient verification error occurs, retry the page later.
                    $verified=$this->verify($r['items'],$deadline);
                    $pdo->beginTransaction();
                    try{
                        $actor=$this->db->actorStatement();
                        $save=$pdo->prepare("INSERT INTO geo_verified(actor_id,login,country,checked_at,node_id)
                            SELECT ?,?,?,?,? WHERE EXISTS(SELECT 1 FROM actors WHERE id=?)
                            ON CONFLICT(actor_id) DO UPDATE SET login=excluded.login,country=excluded.country,checked_at=excluded.checked_at,node_id=excluded.node_id");
                        $checked=gmdate('Y-m-d\TH:i:s\Z');
                        foreach($verified as $id=>[$login,$code,$node]){
                            $actor->execute(['id'=>$id,'login'=>$login,'bot'=>(int)str_ends_with($login,'[bot]'),'seen'=>'1970-01-01T00:00:00Z','source'=>'github-location-search']);
                            $save->execute([$id,$login,$code,$checked,$node,$id]);
                            if(!$save->rowCount())continue;
                            ++$stats['verified'];
                            ++$stats[$code==='ZZ'?'unresolved':'resolved'];
                        }
                        // In a bounded API plan, leave snapshots intact. The
                        // separate geo_verified delta is applied after planned
                        // metrics and discovered IDs at authoritative merge.
                        if($this->db->meta('api_base_generation')===''){
                            self::apply($this->db);
                            $pdo->exec('DELETE FROM geo_verified');
                        }
                        $pdo->commit();
                    }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
                    $next=self::advance($range,$count,count($r['items']),time());
                    $stats['saturated']+=($next['saturated']??0)-($range['saturated']??0);
                    $ranges[$key]=$next;
                }catch(RateLimit $e){throw $e;}
                catch(RuntimeException $e){
                    // Persist a bounded backoff, without retaining raw upstream text.
                    ++$stats['incomplete'];$range['retry']=time()+900;$ranges[$key]=$range;
                    if(preg_match('/HTTP (401|403)/',$e->getMessage()))break;
                }
            }
        }catch(RateLimit $e){
            $key=$e->resource==='graphql'?'graphql_retry_at':'search_retry_at';
            $this->db->setMeta($key,(string)$e->retryAt);
            if($e->resource==='search'){
                // A search cooldown can also be a secondary limit. Do not
                // start another REST lane against the same credential.
                foreach(['rest_retry_at','graphql_retry_at'] as $other)
                    $this->db->setMeta($other,(string)max($e->retryAt,(int)$this->db->meta($other,'0')));
            }
            $stats['retry_at']=gmdate('c',$e->retryAt);
        }finally{
            $this->db->setMeta('geo_state',json_encode(['cursor'=>$cursor%count($terms),'ranges'=>$ranges],JSON_THROW_ON_ERROR));
            $stats['elapsed_seconds']=round(microtime(true)-$start,2);
            $stats['terms_started']=count($ranges);
            if($this->api instanceof Http)$stats['http']=$this->api->telemetry();
            $this->db->setMeta('last_geo',json_encode($stats,JSON_THROW_ON_ERROR));
        }
        return $stats;
    }
}
