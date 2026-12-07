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

    public const VERSION=2;

    public static function query(array $terms,?array $range=null):string
    {
        $q='type:user';
        foreach($terms as $term){
            if(!is_string($term)||$term===''||str_contains($term,'"')||preg_match('/[\\x00-\\x1f]/',$term))throw new RuntimeException('Invalid geographic term');
            $q.=' location:"'.$term.'"';
        }
        if($range!==null)$q.=' created:'.gmdate('Y-m-d\\TH:i:s',$range['lo']).'+00:00..'.gmdate('Y-m-d\\TH:i:s',$range['hi']).'+00:00 sort:joined-asc';
        return $q;
    }

    public static function groupRange(int $now,int $estimated):array
    {
        $hi=$now-1;
        $history=max(1,$now-self::FIRST);
        $width=$estimated<=1000?$history:max(3600,min($history,(int)($history*600/max(1,$estimated))));
        return ['hi'=>$hi,'lo'=>max(self::FIRST,$hi-$width+1),'cursor'=>null,'seen'=>0,'expected'=>null,'ids'=>[],'retry'=>0,'done_until'=>0,'last_turn'=>0,'saturated'=>0];
    }

    public static function splitGroup(array $range,int $count):array
    {
        $width=$range['hi']-$range['lo']+1;
        $newWidth=max(1,min($width-1,(int)floor($width*700/max(1001,$count))));
        $range['lo']=$range['hi']-$newWidth+1;
        return self::restartGroup($range);
    }

    private static function restartGroup(array $range):array
    {
        $range['cursor']=null;$range['seen']=0;$range['expected']=null;$range['ids']=[];
        return $range;
    }

    public static function nextGroup(array $range,int $count,int $now):array
    {
        $next=$range['lo']-1;
        if($next<self::FIRST){
            $range['done_until']=$now;$range['retry']=$now+90*self::DAY;
            return self::restartGroup($range);
        }
        $width=$range['hi']-$range['lo']+1;
        // Adapt to the observed creation density rather than restarting
        // with a fixed month and repeating the same failed split.
        $factor=max(0.5,min(4.0,600/max(1,$count)));
        $range['hi']=$next;
        $range['lo']=max(self::FIRST,$next-max(1,min($next-self::FIRST+1,(int)floor($width*$factor)))+1);
        $range['retry']=0;
        return self::restartGroup($range);
    }

    /** Every fourth request guarantees a round-robin opportunity. Other
     * requests favor large candidate populations, with an aging score so
     * small countries cannot starve. All terms remain eligible. */
    public static function selectGroup(array $groups,array $ranges,array $estimates,int &$cursor,int $turn,int $now):?string
    {
        $keys=array_keys($groups);$n=count($keys);
        if(!$n)return null;
        $eligible=static fn($key)=>(int)($ranges[$key]['retry']??0)<=$now;
        if($turn%4===0){
            for($i=0;$i<$n;$i++){
                $key=$keys[$cursor%$n];$cursor=($cursor+1)%$n;
                if($eligible($key))return $key;
            }
            return null;
        }
        $continuation=null;$progress=0;
        foreach($keys as $key){
            if(!$eligible($key)||empty($ranges[$key]['cursor']))continue;
            $seen=(int)($ranges[$key]['seen']??0);
            if($seen>$progress){$continuation=$key;$progress=$seen;}
        }
        if($continuation!==null)return $continuation;
        $best=null;$score=-1.0;
        foreach($keys as $key){
            if(!$eligible($key))continue;
            $weight=max(1.0,min(32.0,sqrt(max(0,(int)($estimates[$key]['candidates']??0))/1000)));
            $age=max(1,$turn-(int)($ranges[$key]['last_turn']??0));
            $priority=$age*$weight;
            if($priority>$score){$best=$key;$score=$priority;}
        }
        return $best;
    }

    private function search(string $query,?string $cursor,bool $countOnly=false):array
    {
        $fields=$countOnly?'userCount':'userCount pageInfo{hasNextPage endCursor} nodes{__typename ... on User{databaseId id login location createdAt}}';
        $result=$this->api->github('graphql',[
            'query'=>'query($q:String!,$n:Int!,$after:String){search(type:USER,query:$q,first:$n,after:$after){'.$fields.'} rateLimit{cost remaining resetAt}}',
            'variables'=>['q'=>$query,'n'=>$countOnly?1:self::PAGE,'after'=>$cursor],
        ]);
        if(isset($result['_retry_at']))throw new RateLimit((int)$result['_retry_at']);
        foreach($result['errors']??[] as $e){
            if(($e['type']??'')==='RATE_LIMITED')throw new RateLimit(time()+60);
            if(($e['type']??'')==='FORBIDDEN'&&empty($e['path']))throw new RuntimeException('GitHub HTTP 403: geographic search denied');
            // A partial GraphQL page is not evidence that the missing
            // identities are absent. Retry the exact interval instead.
            throw new RuntimeException('Incomplete grouped geographic search');
        }
        $data=$result['data']['search']??null;
        if(!is_array($data)||!is_int($data['userCount']??null)||$data['userCount']<0)throw new RuntimeException('Invalid grouped geographic search');
        $rate=$result['data']['rateLimit']??[];
        if(isset($rate['remaining'])&&$rate['remaining']<10)throw new RateLimit(max(time()+60,(int)strtotime($rate['resetAt']??'')+1));
        return $data;
    }

    public static function validatePage(array $data,array $range):array
    {
        $nodes=$data['nodes']??null;$info=$data['pageInfo']??null;$count=$data['userCount'];
        if(!is_array($nodes)||!is_array($info)||!is_bool($info['hasNextPage']??null)||count($nodes)>self::PAGE)
            throw new RuntimeException('Incomplete geographic page');
        $limit=min(1000,$count);$seen=(int)$range['seen'];
        if($range['expected']!==null&&$range['expected']!==$count)throw new RuntimeException('Search count changed during pagination');
        if(count($nodes)!==min(self::PAGE,max(0,$limit-$seen)))throw new RuntimeException('Geographic page length changed');
        $next=$seen+count($nodes)<$limit;
        if($next&&(!$info['hasNextPage']||!is_string($info['endCursor']??null)||$info['endCursor']===''||$info['endCursor']===$range['cursor']))
            throw new RuntimeException('Invalid geographic cursor');
        if(!$next&&$count<=1000&&$info['hasNextPage'])throw new RuntimeException('Unexpected continuation');
        $verified=[];$previous=array_fill_keys($range['ids']??[],true);
        foreach($nodes as $u){
            $id=$u['databaseId']??null;$node=$u['id']??null;$login=$u['login']??null;
            $created=is_string($u['createdAt']??null)?strtotime($u['createdAt']):false;
            if(($u['__typename']??'')!=='User'||!is_int($id)||$id<1||isset($verified[$id])||isset($previous[$id])||
                !is_string($node)||$node===''||strlen($node)>512||!is_string($login)||
                !preg_match('/^[A-Za-z0-9_-]+(?:\\[bot\\])?$/D',$login)||!array_key_exists('location',$u)||
                (!is_string($u['location'])&&$u['location']!==null)||$created===false||$created<$range['lo']||$created>$range['hi'])
                throw new RuntimeException('Invalid geographic identity or creation range');
            $verified[$id]=[$login,Country::resolve($u['location']),$node];
        }
        return ['verified'=>$verified,'seen'=>$seen+count($nodes),'next'=>$next,'cursor'=>$next?$info['endCursor']:null];
    }

    private function persist(array $verified,array &$stats):void
    {
        $pdo=$this->db->pdo;
        $pdo->beginTransaction();
        try{
            $actor=$this->db->actorStatement();
            $save=$pdo->prepare("INSERT INTO geo_verified(actor_id,login,country,checked_at,node_id)
                SELECT ?,?,?,?,? WHERE EXISTS(SELECT 1 FROM actors WHERE id=?)
                ON CONFLICT(actor_id) DO UPDATE SET login=excluded.login,country=excluded.country,checked_at=excluded.checked_at,node_id=excluded.node_id");
            $checked=gmdate('Y-m-d\\TH:i:s\\Z');
            foreach($verified as $id=>[$login,$code,$node]){
                $actor->execute(['id'=>$id,'login'=>$login,'bot'=>(int)str_ends_with($login,'[bot]'),'seen'=>'1970-01-01T00:00:00Z','source'=>'github-location-search']);
                $save->execute([$id,$login,$code,$checked,$node,$id]);
                if(!$save->rowCount())continue;
                ++$stats['verified'];++$stats[$code==='ZZ'?'unresolved':'resolved'];
            }
            if($this->db->meta('api_base_generation')===''){
                self::apply($this->db);
                $pdo->exec('DELETE FROM geo_verified');
            }
            $pdo->commit();
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }

    public function run(int $seconds,int $requests=240):array
    {
        $start=microtime(true);$deadline=time()+max(0,$seconds);
        $stats=['version'=>self::VERSION,'requests'=>0,'estimate_requests'=>0,'candidates'=>0,'verified'=>0,'resolved'=>0,'unresolved'=>0,'splits'=>0,'incomplete'=>0,'saturated'=>0];
        $groups=Country::discoveryTerms();
        $state=json_decode($this->db->meta('geo_state','{}'),true)?:[];
        $estimates=json_decode($this->db->meta('geo_estimates','{}'),true)?:[];
        if(($state['version']??null)!==self::VERSION){
            // Individual-term cursors cannot prove coverage of a larger
            // union. Retain all verified profiles, restart only search
            // cursors once, and record the protocol migration.
            $state=['version'=>self::VERSION,'cursor'=>0,'turn'=>0,'ranges'=>[]];
            $stats['cursor_migration']=true;
        }
        $cursor=(int)($state['cursor']??0);$turn=(int)($state['turn']??0);$ranges=$state['ranges']??[];
        if(max((int)$this->db->meta('search_retry_at','0'),(int)$this->db->meta('graphql_retry_at','0'))>time())return $stats;
        self::createTable($this->db);
        $nextRequest=0.0;
        try{
            while($stats['requests']<$requests&&time()+3<$deadline){
                $key=self::selectGroup($groups,$ranges,$estimates,$cursor,++$turn,time());
                if($key===null)break;
                $terms=$groups[$key];
                $base=self::query($terms);
                $signature=hash('sha256',$base);
                $estimate=$estimates[$key]??[];
                $range=$ranges[$key]??[];
                // Query changes invalidate a search cursor, never actor data.
                if(($range['query']??'')!==$signature)$range=[];
                if($nextRequest>microtime(true))usleep((int)(($nextRequest-microtime(true))*1000000));
                if(time()+2>=$deadline)break;
                $nextRequest=microtime(true)+2.5;
                ++$stats['requests'];
                try{
                    if(($estimate['query']??'')!==$signature||($estimate['checked_at']??0)<time()-7*self::DAY){
                        $data=$this->search($base,null,true);
                        $estimates[$key]=['candidates'=>$data['userCount'],'checked_at'=>time(),'terms'=>count($terms),'query'=>$signature];
                        ++$stats['estimate_requests'];
                        if(!$range||!empty($range['done_until']))$range=self::groupRange(time(),$data['userCount']);
                        $range['query']=$signature;
                        // A current empty search needs no historical paging.
                        if($data['userCount']===0){$range['done_until']=time();$range['retry']=time()+7*self::DAY;}
                    }else{
                        if(!$range||!empty($range['done_until']))$range=self::groupRange(time(),(int)$estimate['candidates']);
                        $range['query']=$signature;
                        $data=$this->search(self::query($terms,$range),$range['cursor']);
                        $count=$data['userCount'];
                        if($count>1000&&$range['hi']>$range['lo']){
                            ++$stats['splits'];$range=self::splitGroup($range,$count);
                        }else{
                            $page=self::validatePage($data,$range);
                            if($count>1000&&$range['seen']===0){++$stats['saturated'];++$range['saturated'];}
                            $stats['candidates']+=count($page['verified']);
                            $this->persist($page['verified'],$stats);
                            if($page['next']){
                                $range['cursor']=$page['cursor'];$range['seen']=$page['seen'];$range['expected']=$count;
                                $range['ids']=array_merge($range['ids']??[],array_keys($page['verified']));
                            }else $range=self::nextGroup($range,$count,time());
                        }
                    }
                }catch(RateLimit $e){throw $e;}
                catch(\PDOException $e){throw $e;}
                catch(RuntimeException $e){
                    ++$stats['incomplete'];
                    if(!$range)$range=self::groupRange(time(),(int)($estimate['candidates']??0));
                    if($range['hi']>$range['lo']&&in_array($e->getMessage(),['Search count changed during pagination','Geographic page length changed','Invalid geographic cursor','Unexpected continuation'],true))
                        $range=self::splitGroup($range,max(1001,(int)($range['expected']??1001)));
                    else $range=self::restartGroup($range);
                    $range['query']=$signature;$range['retry']=time()+900;
                    if(preg_match('/HTTP (401|403)/',$e->getMessage()))break;
                }
                $range['last_turn']=$turn;$ranges[$key]=$range;
            }
        }catch(RateLimit $e){
            // GraphQL search and annual collection share the same token.
            foreach(['search_retry_at','graphql_retry_at','rest_retry_at'] as $key)
                $this->db->setMeta($key,(string)max($e->retryAt,(int)$this->db->meta($key,'0')));
            $stats['retry_at']=gmdate('c',$e->retryAt);
        }finally{
            $this->db->setMeta('geo_state',json_encode(['version'=>self::VERSION,'cursor'=>$cursor,'turn'=>$turn,'ranges'=>$ranges],JSON_THROW_ON_ERROR));
            $this->db->setMeta('geo_estimates',json_encode($estimates,JSON_THROW_ON_ERROR));
            $stats['elapsed_seconds']=round(microtime(true)-$start,2);
            $stats['groups_started']=count($ranges);$stats['groups_estimated']=count($estimates);
            $stats['groups_total']=count($groups);
            if($this->api instanceof Http)$stats['http']=$this->api->telemetry();
            $this->db->setMeta('last_geo',json_encode($stats,JSON_THROW_ON_ERROR));
        }
        return $stats;
    }
}
