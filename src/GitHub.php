<?php
declare(strict_types=1);

namespace CommitAtlas;

use RuntimeException;

final class GitHub
{
    private int $batchSize = 12;
    private int $batchMaximum = 32;
    private int $queries = 0;
    private float $querySeconds = 0.0;
    private int $splitQueries = 0;
    private int $consecutiveFailures = 0;
    private int $cachedFields = 0;
    private int $nodeLookups = 0;
    private int $identityCooldowns = 0;
    private array $errors = [];
    private const PARTS=['totalCommitContributions'=>'commits','restrictedContributionsCount'=>'restricted','contributionCalendar'=>'calendar'];
    private const FIELDS=['totalCommitContributions','restrictedContributionsCount','contributionCalendar{totalContributions}'];

    public function __construct(private readonly Database $db, private readonly GitHubApi $http) {}

    private function query(array $fields): array
    {
        return $this->queryRaw('query{rateLimit{remaining resetAt} '.implode(' ',$fields).'}');
    }

    private function queryRaw(string $query): array
    {
        ++$this->queries;
        $start=microtime(true);
        try {
            return $this->http->github('graphql',['query'=>$query]);
        } finally {
            $this->querySeconds+=microtime(true)-$start;
        }
    }

    private function nodeInfo(int $id): array
    {
        $stmt=$this->db->pdo->prepare('SELECT node_id,resolve_required FROM actor_nodes WHERE actor_id=?');
        $stmt->execute([$id]);
        return $stmt->fetch()?:['node_id'=>null,'resolve_required'=>0];
    }

    private function rememberNode(int $id,mixed $nodeId): void
    {
        if(!is_string($nodeId)||$nodeId===''||strlen($nodeId)>512)return;
        // Do not derive or decode IDs: GitHub may change the representation.
        $s=$this->db->pdo->prepare('INSERT INTO actor_nodes(actor_id,node_id,resolve_required) SELECT id,?,0 FROM actors WHERE id=? ON CONFLICT(actor_id) DO UPDATE SET node_id=excluded.node_id,resolve_required=0 WHERE actor_nodes.node_id IS NOT excluded.node_id OR actor_nodes.resolve_required<>0');
        $s->execute([$nodeId,$id]);
    }

    private function resolveRequired(int $id):void
    {
        $s=$this->db->pdo->prepare('INSERT INTO actor_nodes(actor_id,node_id,resolve_required) VALUES (?,NULL,1) ON CONFLICT(actor_id) DO UPDATE SET resolve_required=1');
        $s->execute([$id]);
    }

    private function parts(int $id,string $start,string $end): array
    {
        $s=$this->db->pdo->prepare('SELECT commits,restricted,calendar FROM metric_parts WHERE actor_id=? AND window_start=? AND window_end=?');
        $s->execute([$id,$start,$end]);
        $row=$s->fetch();
        if(!$row)return [];
        $result=[];
        foreach(self::PARTS as $field=>$column){
            if($row[$column]!==null)$result[$field]=$field==='contributionCalendar'?['totalContributions'=>(int)$row[$column]]:(int)$row[$column];
        }
        return $result;
    }

    private function retainParts(int $id,string $start,string $end,array $counts): array
    {
        $values=[];
        foreach(self::PARTS as $field=>$column){
            $v=$field==='contributionCalendar'?($counts[$field]['totalContributions']??null):($counts[$field]??null);
            $values[$column]=is_int($v)&&$v>=0?$v:null;
        }
        if(count(array_filter($values,static fn($v)=>$v!==null))===0)return $this->parts($id,$start,$end);
        $s=$this->db->pdo->prepare(<<<'SQL'
INSERT INTO metric_parts(actor_id,window_start,window_end,commits,restricted,calendar,updated_at)
VALUES (?,?,?,?,?,?,?)
ON CONFLICT(actor_id) DO UPDATE SET
commits=CASE WHEN metric_parts.window_start=excluded.window_start AND metric_parts.window_end=excluded.window_end THEN COALESCE(excluded.commits,metric_parts.commits) ELSE excluded.commits END,
restricted=CASE WHEN metric_parts.window_start=excluded.window_start AND metric_parts.window_end=excluded.window_end THEN COALESCE(excluded.restricted,metric_parts.restricted) ELSE excluded.restricted END,
calendar=CASE WHEN metric_parts.window_start=excluded.window_start AND metric_parts.window_end=excluded.window_end THEN COALESCE(excluded.calendar,metric_parts.calendar) ELSE excluded.calendar END,
window_start=excluded.window_start,window_end=excluded.window_end,updated_at=excluded.updated_at
SQL);
        $s->execute([$id,$start,$end,$values['commits'],$values['restricted'],$values['calendar'],gmdate('Y-m-d\TH:i:s\Z')]);
        return $this->parts($id,$start,$end);
    }

    private function missingFields(array $parts): array
    {
        return array_values(array_filter(self::FIELDS,static function(string $field) use($parts):bool{
            $key=strtok($field,'{');
            return !array_key_exists($key,$parts);
        }));
    }

    private function recordError(string $type): void
    {
        // Only known categories: never persist login, query, token, or arbitrary upstream error text.
        $type=preg_match('/^[A-Z0-9_]{1,50}$/D',$type)?$type:'OTHER';
        $this->errors[$type]=($this->errors[$type]??0)+1;
    }

    public function discover(int $pages, int $seconds = 120): int
    {
        $total=0;
        $started=microtime(true);
        $deadline=time()+$seconds;
        $resume=(int)$this->db->meta('rest_retry_at','0');
        if($resume>time())return 0;
        try{
            for($i=0;$i<$pages && time()<$deadline;++$i){
                $cursor=(int)$this->db->meta('users_since','0');
                $users=$this->http->github('users?per_page=100&since='.$cursor);
                if($users===[])break;
                if(!array_is_list($users))throw new RuntimeException('Unexpected public user listing');
                usort($users,static fn(array $a,array $b):int=>(int)$a['id']<=>(int)$b['id']);
                $previous=$cursor;
                $processed=0;
                $this->db->pdo->beginTransaction();
                try{
                    $stmt=$this->db->actorStatement();
                    foreach($users as $user){
                        $id=(int)($user['id']??0);
                        if($id<=$cursor)continue;
                        $cursor=$id;
                        if(!in_array($user['type']??'', ['User','Bot'],true))continue;
                        $login=$user['login']??'';
                        if(!is_string($login)||!preg_match('/^[A-Za-z0-9_-]+(?:\[bot\])?$/D',$login))continue;
                        $stmt->execute(['id'=>$id,'login'=>$login,'bot'=>(int)(($user['type']??'')==='Bot'||str_ends_with($login,'[bot]')),
                            'seen'=>'1970-01-01T00:00:00Z','source'=>'github-users']);
                        $this->rememberNode($id,$user['node_id']??null);
                        ++$processed;
                    }
                    if($cursor<=$previous){
                        $this->db->pdo->rollBack();
                        break;
                    }
                    $this->db->setMeta('users_since',(string)$cursor);
                    $this->db->pdo->commit();
                    $total+=$processed;
                }catch(\Throwable $e){
                    if($this->db->pdo->inTransaction())$this->db->pdo->rollBack();
                    throw $e;
                }
                // Reserve part of the REST budget for account rename/identity fallbacks.
                if($this->http instanceof Http){
                    $remaining=$this->http->telemetry()['rate_limits']['rest']['remaining']??-1;
                    if($remaining>=0 && $remaining<=150)break;
                }
            }
            $this->db->setMeta('rest_retry_at','0');
        }catch(RateLimit $e){
            $this->db->setMeta('rest_retry_at',(string)$e->retryAt);
        }finally{
            $stats=['processed'=>$total,'elapsed_seconds'=>round(microtime(true)-$started,2),'cursor'=>(int)$this->db->meta('users_since','0')];
            if($this->http instanceof Http)$stats['http']=$this->http->telemetry();
            $this->db->setMeta('last_discover',json_encode($stats,JSON_THROW_ON_ERROR));
        }
        return $total;
    }

    public function profileCandidates(int $limit,int $now):array
    {
        if($limit<=0)return [];
        $pdo=$this->db->pdo;
        $where='profile_at IS NULL AND metrics_at IS NULL AND failures=0 AND next_attempt<='.$now;
        $recent=$pdo->query("SELECT id,login,bot,failures FROM actors WHERE $where AND seen_at>'1970-01-01T00:00:00Z' ORDER BY seen_at DESC,id LIMIT ".(int)ceil($limit/2))->fetchAll();
        $old=$pdo->query("SELECT id,login,bot,failures FROM actors WHERE $where ORDER BY id LIMIT ".$limit)->fetchAll();
        $active=$limit>=100?$pdo->query("SELECT a.id,a.login,a.bot,a.failures FROM rolling r JOIN actors a ON a.id=r.actor_id WHERE a.profile_at IS NULL AND a.metrics_at IS NULL AND a.failures=0 AND a.next_attempt<=$now ORDER BY r.score DESC,r.actor_id LIMIT ".(int)ceil($limit*0.40))->fetchAll():[];
        $rows=[];$queues=[$active,$recent,$old];$offsets=[0,0,0];
        while(count($rows)<$limit){
            $progress=false;
            foreach($queues as $i=>$queue){
                while(isset($queue[$offsets[$i]])){
                    $row=$queue[$offsets[$i]++];
                    if(!isset($rows[$row['id']])){$rows[$row['id']]=$row;$progress=true;break;}
                }
                if(count($rows)>=$limit)break;
            }
            if(!$progress)break;
        }
        return array_values($rows);
    }

    /**
     * Profile/location enrichment is independent of costly contribution
     * collections. An already checked profile (including a verified null
     * location) is not queried in this initial discovery lane again.
     */
    public function profiles(int $limit,int $seconds=90):array
    {
        $started=microtime(true);
        $stats=['attempted'=>0,'updated'=>0,'requests'=>0,'node_lookups'=>0,'deferred'=>0];
        $resume=(int)$this->db->meta('graphql_retry_at','0');
        if($limit<=0||$resume>time())return $stats;
        $deadline=time()+$seconds;
        $rows=$this->profileCandidates($limit,time());
        $bad=0;$batchSize=64;
        $rows=array_values($rows);
        try{
            for($offset=0;$offset<count($rows)&&time()<$deadline;){
                $batch=array_slice($rows,$offset,$batchSize);
                $offset+=count($batch);
                $fields=[];$known=[];
                foreach($batch as $row){
                    $id=(int)$row['id'];
                    $node=$this->nodeInfo($id);
                    if($node['node_id']!==null&&!$node['resolve_required']){
                        $known[]=['actor'=>$id,'node'=>$node['node_id']];
                        ++$stats['node_lookups'];
                    }else{
                        $fields[]='u'.$id.':user(login:'.json_encode($row['login'],JSON_THROW_ON_ERROR).'){databaseId id login location}';
                    }
                }
                if($known)$fields[]='known:nodes(ids:'.json_encode(array_column($known,'node'),JSON_THROW_ON_ERROR).'){__typename ... on User{databaseId id login location}}';
                ++$stats['requests'];
                $stats['attempted']+=count($batch);
                try{$result=$this->query($fields);}
                catch(RateLimit $e){throw $e;}
                catch(RuntimeException $e){
                    if(preg_match('/HTTP (401|403|429)/',$e->getMessage()))throw $e;
                    $batchSize=max(8,intdiv($batchSize,2));
                    if(++$bad>=3)break;
                    continue;
                }
                $bad=0;
                $data=$result['data']??[];
                $expected=array_fill_keys(array_column($known,'actor'),true);
                foreach(($data['known']??[]) as $u){
                    if(is_array($u)&&isset($expected[(int)($u['databaseId']??0)]))$data['u'.(int)$u['databaseId']]=$u;
                }
                $missing=[];$locationFailed=[];$global=null;
                foreach(($result['errors']??[]) as $e){
                    $path=$e['path']??[];
                    $alias=$path[0]??null;$id=null;$root=false;
                    if(is_string($alias)&&preg_match('/^u([0-9]+)$/D',$alias,$m)){
                        $id=(int)$m[1];$root=count($path)===1;
                    }elseif($alias==='known'&&isset($path[1])&&is_int($path[1])&&isset($known[$path[1]])){
                        $id=$known[$path[1]]['actor'];$root=count($path)===2;
                    }
                    if($id!==null&&$root&&($e['type']??'')==='NOT_FOUND')$missing[$id]=true;
                    if($id!==null&&end($path)==='location')$locationFailed[$id]=true;
                    if(!$path&&($e['type']??'')==='RATE_LIMITED')$global=new RateLimit(time()+60);
                    if(!$path&&($e['type']??'')==='FORBIDDEN')$global=new RuntimeException('GraphQL global permission error');
                }
                foreach($batch as $row){
                    $id=(int)$row['id'];
                    $u=$data['u'.$id]??null;
                    if(is_array($u)&&(int)($u['databaseId']??0)===$id&&isset($u['login'])){
                        if(isset($locationFailed[$id]))unset($u['location']);
                        $this->persistProfile($id,$u);
                        if(array_key_exists('location',$u))++$stats['updated'];
                    }elseif(isset($missing[$id])&&!isset($result['_retry_at'])&&$global===null){
                        $this->resolveRequired($id);
                        $this->defer($row);
                        ++$stats['deferred'];
                    }
                }
                if(isset($result['_retry_at']))throw new RateLimit((int)$result['_retry_at']);
                if($global!==null)throw $global;
                if(isset($data['rateLimit']['remaining'])&&$data['rateLimit']['remaining']<5){
                    throw new RateLimit(max(time()+60,(int)strtotime($data['rateLimit']['resetAt']??'')+1));
                }
            }
        }catch(RateLimit $e){
            $this->db->setMeta('graphql_retry_at',(string)$e->retryAt);
            $stats['retry_at']=gmdate('c',$e->retryAt);
        }finally{
            $stats['elapsed_seconds']=round(microtime(true)-$started,2);
            if($this->http instanceof Http)$stats['http']=$this->http->telemetry();
            $this->db->setMeta('last_profiles',json_encode($stats,JSON_THROW_ON_ERROR));
        }
        return $stats;
    }

    private function persistProfile(int $id,array $user):void
    {
        $has=array_key_exists('location',$user);
        $now=gmdate('Y-m-d\\TH:i:s\\Z');
        $this->rememberNode($id,$user['node_id']??(isset($user['databaseId'])?($user['id']??null):null));
        $stmt=$this->db->pdo->prepare('UPDATE actors SET login=?,country=CASE WHEN CAST(? AS INTEGER) THEN ? ELSE country END,profile_at=CASE WHEN CAST(? AS INTEGER) THEN ? ELSE profile_at END,bot=MAX(bot,CAST(? AS INTEGER)) WHERE id=?');
        $stmt->execute([$user['login'],(int)$has,Country::resolve($user['location']??null),(int)$has,$now,(int)(($user['type']??'')==='Bot'),$id]);
    }

    /**
     * A bounded country-stratified queue prioritizes observed activity within
     * each resolved country. An independent ID-range exploration lane avoids
     * exclusive reliance on observed public activity or the oldest IDs.
     * Neither lane excludes a user from subsequent exhaustive discovery.
     */
    private function regionalCandidates(int $limit,int $now):array
    {
        if($limit<1)return [];
        $pdo=$this->db->pdo;
        $countries=$pdo->query("SELECT DISTINCT country FROM actors WHERE country<>'ZZ' AND metrics_at IS NULL AND failures=0 ORDER BY country")->fetchAll(\PDO::FETCH_COLUMN);
        if(!$countries)return [];
        $quota=max(1,(int)ceil($limit/count($countries)));
        $q=$pdo->prepare("SELECT a.id,a.login,a.bot,a.failures,a.profile_at FROM actors a LEFT JOIN rolling r ON r.actor_id=a.id WHERE a.country=? AND a.country<>'ZZ' AND a.metrics_at IS NULL AND a.failures=0 AND a.next_attempt<=? ORDER BY COALESCE(r.score,0) DESC,a.id LIMIT ".$quota);
        $queues=[];
        // Rotate the starting country so even very short cycles remain fair.
        $offset=intdiv($now,3600)%count($countries);
        $countries=array_merge(array_slice($countries,$offset),array_slice($countries,0,$offset));
        foreach($countries as $code){$q->execute([$code,$now]);$queues[]=$q->fetchAll();}
        $rows=[];
        for($i=0;$i<$quota&&count($rows)<$limit;$i++){
            foreach($queues as $queue){
                if(isset($queue[$i]))$rows[]=$queue[$i];
                if(count($rows)>=$limit)break;
            }
        }
        return $rows;
    }

    private function explorationCandidates(int $limit,int $now):array
    {
        if($limit<1)return [];
        $pdo=$this->db->pdo;$max=(int)$pdo->query('SELECT MAX(id) FROM actors')->fetchColumn();
        if($max<1)return [];
        $q=$pdo->prepare('SELECT id,login,bot,failures,profile_at FROM actors WHERE id>=? AND metrics_at IS NULL AND failures=0 AND next_attempt<=? ORDER BY id LIMIT '.max(1,(int)ceil($limit/8)));
        $rows=[];
        for($i=0;$i<8;$i++){
            $seed=(int)hexdec(substr(hash('sha256',intdiv($now,3600).':'.$i),0,12));
            $q->execute([1+$seed%$max,$now]);
            foreach($q->fetchAll() as $row)$rows[$row['id']]=$row;
        }
        return array_slice(array_values($rows),0,$limit);
    }

    /**
     * Walk only the measured-account age index, independently of the much
     * larger pending population. All measured tiers share the same key:
     * one bounded age-range scan is cheaper than scanning that range three
     * times. Order by sample window end rather than retry completion time.
     */
    private function staleCandidates(int $limit,int $now):array
    {
        if($limit<=0)return [];
        $pdo=$this->db->pdo;
        $sample='COALESCE(window_end,metrics_at)';
        $q=$pdo->prepare("SELECT id,login,bot,failures,profile_at FROM actors
            WHERE metrics_at IS NOT NULL AND failures=0 AND next_attempt<=CAST(? AS INTEGER)
            AND $sample<? AND (seen_at>$sample OR (COALESCE(all_contributions,0)>0 AND $sample<?) OR $sample<?)
            ORDER BY $sample,id LIMIT $limit");
        $q->execute([$now,gmdate('Y-m-d\\TH:i:s\\Z',$now-7*86400),gmdate('Y-m-d\\TH:i:s\\Z',$now-30*86400),gmdate('Y-m-d\\TH:i:s\\Z',$now-90*86400)]);
        return $q->fetchAll();
    }

    public function annualCandidates(int $limit,int $now):array
    {
        $pdo=$this->db->pdo;
        $end7=$pdo->quote(gmdate('Y-m-d\\TH:i:s\\Z',$now-7*86400));
        $end30=$pdo->quote(gmdate('Y-m-d\\TH:i:s\\Z',$now-30*86400));
        $end90=$pdo->quote(gmdate('Y-m-d\\TH:i:s\\Z',$now-90*86400));
        $sample='COALESCE(window_end,metrics_at)';
        // New accounts get the majority of the work. A complete annual sample is
        // never requested again for the same window. Observed activity accelerates
        // refresh, but absence of an event is not evidence of no GitHub activity.
        $due="(metrics_at IS NULL OR ($sample<$end7 AND (seen_at>$sample OR (COALESCE(all_contributions,0)>0 AND $sample<$end30) OR $sample<$end90)))";
        $condition='next_attempt <= '.$now.' AND '.$due;
        $retryLimit=max(1,(int)ceil($limit*0.20));
        $retryRows=$pdo->query('SELECT id,login,bot,failures,profile_at FROM actors WHERE '.$condition.' AND failures>0 ORDER BY next_attempt,id LIMIT '.$limit)->fetchAll();
        $normalLimit=$retryRows ? max(0,$limit-$retryLimit) : $limit;
        // Pending candidates need no measured-sample OR predicate.
        $select='SELECT id,login,bot,failures,profile_at FROM actors WHERE next_attempt <= '.$now.' AND failures=0';
        $recent=$pdo->query($select.' AND metrics_at IS NULL AND seen_at > '.$pdo->quote(gmdate('Y-m-d',$now-7*86400))." AND seen_at>'1970-01-01T00:00:00Z' ORDER BY seen_at DESC,id LIMIT ".(int)ceil($normalLimit*0.25))->fetchAll();
        $active=$pdo->query('SELECT a.id,a.login,a.bot,a.failures,a.profile_at FROM rolling r JOIN actors a ON a.id=r.actor_id WHERE a.next_attempt <= '.$now.' AND a.failures=0 AND a.metrics_at IS NULL ORDER BY r.score DESC,r.actor_id LIMIT '.(int)ceil($normalLimit*0.30))->fetchAll();
        // Avoid sorting the entire unmeasured population by COALESCE(metrics_at).
        $old=$pdo->query($select.' AND metrics_at IS NULL ORDER BY id LIMIT '.$normalLimit)->fetchAll();
        if($normalLimit>=100){
            $regional=$this->regionalCandidates((int)ceil($normalLimit*0.30),$now);
            $explore=$this->explorationCandidates((int)ceil($normalLimit*0.10),$now);
            $mixed=[];
            for($i=0;count($mixed)<$normalLimit&&($i<count($regional)||$i<count($old)||$i<count($explore));$i++){
                foreach([$regional[$i]??null,$old[$i]??null,$explore[$i]??null] as $row){
                    if($row!==null)$mixed[$row['id']]=$row;
                    if(count($mixed)>=$normalLimit)break;
                }
            }
            $old=array_values($mixed);
        }
        $stale=$this->staleCandidates(count($old)<$normalLimit?$normalLimit:(int)ceil($normalLimit*0.10),$now);
        return [$recent,$active,$stale,$old,$retryRows,$normalLimit,$retryLimit];
    }

    public function refresh(int $limit, int $seconds = 240, ?array $plannedQueues = null): array
    {
        $deadline = time() + $seconds;
        // Reserve capacity both for new/active accounts and for the oldest outstanding work.
        $limit = max(0, $limit);
        if ($limit === 0) {
            return ['attempted'=>0,'updated'=>0,'deferred'=>0];
        }
        $stats = ['attempted'=>0,'updated'=>0,'deferred'=>0];
        $resume=(int)$this->db->meta('graphql_retry_at','0');
        if($resume>time()){
            return $stats+['retry_at'=>gmdate('c',$resume),'reason'=>'rate-limit cooldown'];
        }
        $this->db->syncRolling();
        $pdo = $this->db->pdo;
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time()-7*86400);
        $pdo->prepare('DELETE FROM metric_parts WHERE window_end<?')->execute([$cutoff]);
        [$recent,$active,$stale,$old,$retryRows,$normalLimit,$retryLimit]=$plannedQueues??$this->annualCandidates($limit,time());
        // Round-robin, not concatenation: even a short cycle services every nonempty tier.
        $rows=[];
        $queues=[$recent,$active,$stale,$old];
        $offsets=[0,0,0,0];
        while(count($rows)<$normalLimit){
            $progress=false;
            foreach($queues as $i=>$queue){
                while(isset($queue[$offsets[$i]])){
                    $row=$queue[$offsets[$i]++];
                    if(!isset($rows[$row['id']])){
                        $rows[$row['id']]=$row;
                        $progress=true;
                        break;
                    }
                }
                if(count($rows)>=$normalLimit)break;
            }
            if(!$progress)break;
        }
        $end = new \DateTimeImmutable('today UTC');
        $start = $end->modify('-365 days')->format('Y-m-d\TH:i:s\Z');
        $end = $end->modify('-1 second')->format('Y-m-d\TH:i:s\Z');
        $this->batchSize=max(2,min($this->batchMaximum,(int)$this->db->meta('graphql_batch_v3','8')));
        $heavyBatch=max(1,min(8,(int)$this->db->meta('graphql_heavy_batch_v1','2')));
        $cohorts=['ordinary'=>['requests'=>0,'attempted'=>0,'updated'=>0,'seconds'=>0.0],
            'active'=>['requests'=>0,'attempted'=>0,'updated'=>0,'seconds'=>0.0]];
        $this->queries=0;$this->querySeconds=0;$this->splitQueries=0;$this->consecutiveFailures=0;$this->cachedFields=0;$this->nodeLookups=0;$this->identityCooldowns=0;$this->errors=[];
        $started=microtime(true);
        $activeIds=array_fill_keys(array_column($active,'id'),true);
        $heavy=[];$normal=[];
        foreach($rows as $row){
            if(isset($activeIds[$row['id']]))$heavy[]=$row;
            else $normal[]=$row;
        }
        $rows=array_values($rows);
        $retryBudget=$retryRows && $rows ? max(1,(int)floor($seconds*0.20)) : $seconds;
        $normalDeadline=$retryRows && $rows ? $deadline-$retryBudget : $deadline;
        $stats['retry_attempted']=0;
        $stats['retry_updated']=0;
        try{
            $offset=0;$heavyOffset=0;$turn=0;
            while(($offset<count($normal)||$heavyOffset<count($heavy)) && time()<$normalDeadline){
                // Never put several unusually active profiles into ordinary batches.
                // Alternate independent cohorts; retain every account in the queue.
                $isHeavy=$heavyOffset<count($heavy) && ($offset>=count($normal)||$turn++%4===3);
                if($isHeavy){
                    $batch=array_slice($heavy,$heavyOffset,$heavyBatch);$heavyOffset+=count($batch);
                }else{
                    $batch=array_slice($normal,$offset,$this->batchSize);$offset+=count($batch);
                }
                $before=$this->splitQueries;
                $priorAttempted=$stats['attempted'];$priorUpdated=$stats['updated'];$priorRequests=$this->queries;
                $t=microtime(true);
                $this->batch($batch,$start,$end,$stats,$normalDeadline);
                $elapsed=microtime(true)-$t;
                $cohort=$isHeavy?'active':'ordinary';
                $cohorts[$cohort]['requests']+=$this->queries-$priorRequests;
                $cohorts[$cohort]['attempted']+=$stats['attempted']-$priorAttempted;
                $cohorts[$cohort]['updated']+=$stats['updated']-$priorUpdated;
                $cohorts[$cohort]['seconds']+=$elapsed;
                if($isHeavy){
                    $heavyBatch=self::tuneActiveBatch($heavyBatch,count($batch),$stats['updated']-$priorUpdated,$elapsed,$this->splitQueries>$before);
                }else{
                    if($this->splitQueries>$before || $elapsed>9.5){
                        $this->batchSize=max(2,intdiv($this->batchSize,2));
                    }elseif($elapsed<4.0 && count($batch)===$this->batchSize){
                        $this->batchSize=min($this->batchMaximum,$this->batchSize+2);
                    }
                }
            }
            // Never let expensive alias recovery consume the normal discovery lane.
            // Existing failures are eligible independently and receive a bounded share.
            $retryDeadline=min($deadline,time()+$retryBudget);
            $retryCount=$rows ? $retryLimit : $limit;
            $retryRows=array_slice($retryRows,0,min($retryCount,max(0,$limit-$stats['attempted'])));
            $retryGroups=[];$singles=[];
            $sample=$pdo->prepare('SELECT window_start,window_end FROM metric_parts WHERE actor_id=? AND window_end>=? AND window_end<=?');
            foreach($retryRows as $row){
                $sample->execute([$row['id'],$cutoff,$end]);
                $window=$sample->fetch()?:['window_start'=>$start,'window_end'=>$end];
                $node=$this->nodeInfo((int)$row['id']);
                $parts=$this->parts((int)$row['id'],$window['window_start'],$window['window_end']);
                $item=['row'=>$row,'start'=>$window['window_start'],'end'=>$window['window_end']];
                if($node['node_id']!==null&&!$node['resolve_required']&&$parts&&(int)$row['failures']<=3){
                    $key=$item['start'].'|'.$item['end'].'|'.implode(',',$this->missingFields($parts));
                    $retryGroups[$key][]=$item;
                }else $singles[]=$item;
            }
            $queue=[];
            foreach($retryGroups as $group){
                foreach(array_chunk($group,max(2,min(6,$heavyBatch+1))) as $batch)$queue[]=$batch;
            }
            // Alternate grouped retries with identity recovery; no cohort
            // can consume all retry time in a short cycle.
            $work=[];
            for($i=0;$i<max(count($queue),count($singles));$i++){
                if(isset($queue[$i]))$work[]=$queue[$i];
                if(isset($singles[$i]))$work[]=[$singles[$i]];
            }
            $stats['retry_grouped_accounts']=0;
            foreach($work as $group){
                if(time()>=$retryDeadline)break;
                $attempted=$stats['attempted'];$updated=$stats['updated'];
                $batch=array_column($group,'row');
                if(count($batch)>1)$stats['retry_grouped_accounts']+=count($batch);
                // Grouped failure is deferred, without immediate per-user
                // fan-out. Singletons retain rename/NOT_FOUND recovery.
                $this->batch($batch,$group[0]['start'],$group[0]['end'],$stats,$retryDeadline,count($batch)===1);
                $stats['retry_attempted']+=$stats['attempted']-$attempted;
                $stats['retry_updated']+=$stats['updated']-$updated;
            }
            $this->db->setMeta('graphql_retry_at','0');
        }catch(RateLimit $e){
            $this->db->setMeta('graphql_retry_at',(string)$e->retryAt);
            $stats['retry_at']=gmdate('c',$e->retryAt);
        }finally{
            $this->db->setMeta('graphql_batch_v3',(string)$this->batchSize);
            $this->db->setMeta('graphql_heavy_batch_v1',(string)$heavyBatch);
            foreach($cohorts as &$cohort)$cohort['seconds']=round($cohort['seconds'],2);
            unset($cohort);
            $stats['cohorts']=$cohorts;
            $stats['next_active_batch']=$heavyBatch;
            $stats+=['elapsed_seconds'=>round(microtime(true)-$started,2),'graphql_requests'=>$this->queries,'graphql_seconds'=>round($this->querySeconds,2),'split_queries'=>$this->splitQueries,'next_batch'=>$this->batchSize,'cached_fields_reused'=>$this->cachedFields,'node_lookups'=>$this->nodeLookups,'identity_cooldowns'=>$this->identityCooldowns,'errors'=>$this->errors];
            if($this->http instanceof Http)$stats['http']=$this->http->telemetry();
            $this->db->setMeta('last_refresh',json_encode($stats,JSON_THROW_ON_ERROR));
        }
        return $stats;
    }

    /** Separate AIMD controller for high-observed-activity profiles.
     * Observed activity is a scheduling hint, not a measure of query cost.
     */
    public static function tuneActiveBatch(int $current,int $requested,int $updated,float $seconds,bool $failed):int
    {
        $current=max(1,min(8,$current));
        if($failed||$seconds>=8.5)return max(1,intdiv($current,2));
        if($requested===$current&&$updated===$requested&&$seconds<4.0)return min(8,$current+1);
        return $current;
    }

    private function batch(array $rows, string $start, string $end, array &$stats, int $deadline, bool $retryMode=false): void
    {
        if (!$rows || time() >= $deadline) {
            return;
        }
        // A NOT_FOUND from the previous attempt is a reason to resolve by
        // immutable REST ID, not repeat the same obsolete login query.
        if($retryMode && count($rows)===1 && $this->nodeInfo((int)$rows[0]['id'])['resolve_required']){
            if($this->single($rows[0],$start,$end,$deadline)){
                ++$stats['updated'];
            }else{
                $this->defer($rows[0]);
                ++$stats['deferred'];
            }
            ++$stats['attempted'];
            return;
        }
        $fields=[];$groups=[];
        foreach($rows as $row){
            $id=(int)$row['id'];
            $parts=$this->parts($id,$start,$end);
            $this->cachedFields+=count($parts);
            $missing=$this->missingFields($parts);
            $profileFresh=isset($row['profile_at'])&&$row['profile_at']>=gmdate('Y-m-d\\TH:i:s\\Z',time()-90*86400);
            $selection='databaseId id login'.($profileFresh?'':' location').($missing?' contributionsCollection(from:"'.$start.'",to:"'.$end.'"){'.implode(' ',$missing).'}':'');
            $node=$this->nodeInfo($id);
            if($node['node_id']!==null && !$node['resolve_required']){
                // Group only identical field selections so a retry never
                // discards the benefit of the partial-field cache.
                $groups[$selection][]=['actor'=>$id,'node'=>$node['node_id']];
                ++$this->nodeLookups;
            }else{
                $fields[]='u'.$id.':user(login:'.json_encode($row['login'],JSON_THROW_ON_ERROR).'){'.$selection.'}';
            }
        }
        $nodeGroups=[];
        foreach($groups as $selection=>$members){
            $alias='g'.count($nodeGroups);
            $fields[]=$alias.':nodes(ids:'.json_encode(array_column($members,'node'),JSON_THROW_ON_ERROR).'){... on User{'.$selection.'}}';
            $nodeGroups[$alias]=$members;
        }
        try {
            $result = $this->query($fields);
            $this->consecutiveFailures=0;
        } catch (RateLimit $e) {
            throw $e;
        } catch (RuntimeException $e) {
            // Authentication, rate limits and outages are global errors; keep all prior data.
            if (preg_match('/HTTP (401|403|429)/', $e->getMessage())) {
                throw $e;
            }
            $this->recordError(preg_match('/HTTP (\d{3})/',$e->getMessage(),$m)?'HTTP_'.$m[1]:'NETWORK_OR_OTHER');
            if (++$this->consecutiveFailures >= 4) {
                throw new RuntimeException('GitHub repeatedly failed; retained successful samples',0,$e);
            }
            // A failed whole request reduces the next batch size; retry its
            // members in the dedicated lane instead of recursively blocking progress.
            if(count($rows)>1)++$this->splitQueries;
            foreach ($rows as $row) {
                $this->defer($row);
                ++$stats['attempted'];
                ++$stats['deferred'];
            }
            return;
        }
        $global=null;$missingIdentities=[];$locationFailed=[];
        foreach ($result['errors'] ?? [] as $error) {
            $type=(string)($error['type']??'UNKNOWN');
            $this->recordError($type);
            $path=$error['path']??[];
            if($path&&end($path)==='location'){
                $alias=$path[0]??null;
                if(is_string($alias)&&preg_match('/^u([0-9]+)$/D',$alias,$m))$locationFailed[(int)$m[1]]=true;
                elseif(is_string($alias)&&isset($nodeGroups[$alias])&&isset($path[1])&&is_int($path[1])&&isset($nodeGroups[$alias][$path[1]]))$locationFailed[$nodeGroups[$alias][$path[1]]['actor']]=true;
            }
            if($type==='NOT_FOUND'){
                $path=$error['path']??[];
                $alias=$path[0]??null;
                if(is_string($alias)&&preg_match('/^u([0-9]+)$/D',$alias,$m)&&count($path)===1){
                    $missingIdentities[(int)$m[1]]=true;
                }elseif(is_string($alias)&&isset($nodeGroups[$alias])&&isset($path[1])&&is_int($path[1])&&count($path)===2&&isset($nodeGroups[$alias][$path[1]])){
                    $missingIdentities[$nodeGroups[$alias][$path[1]]['actor']]=true;
                }
            }
            if(in_array($type,['RATE_LIMITED','FORBIDDEN'],true)&&empty($error['path'])){
                $global=$type==='RATE_LIMITED'
                    ?new RateLimit(max(time()+60,(int)($result['_retry_at']??0)))
                    :new RuntimeException('GraphQL global permission error');
            }
        }
        $data=$result['data']??[];
        // Reassociate by immutable numeric ID, never by array position alone.
        foreach($nodeGroups as $alias=>$members){
            $expected=array_fill_keys(array_column($members,'actor'),true);
            foreach(($data[$alias]??[]) as $u){
                if(is_array($u)&&isset($expected[(int)($u['databaseId']??0)])){
                    $data['u'.(int)$u['databaseId']]=$u;
                }
            }
        }
        $failed=[];
        foreach ($rows as $row) {
            $u = $data['u'.$row['id']] ?? null;
            if(is_array($u) && (int)($u['databaseId']??0)===(int)$row['id'] && isset($u['login'])){
                if(isset($locationFailed[(int)$row['id']]))unset($u['location']);
                $incoming=is_array($u['contributionsCollection']??null)?$u['contributionsCollection']:[];
                $c=$this->validCounts($incoming)?$incoming:$this->retainParts((int)$row['id'],$start,$end,$incoming);
                if(count($c)===3 && !$this->validCounts($c)){
                    // Inconsistent partial counts must not permanently poison the cache.
                    $this->db->pdo->prepare('DELETE FROM metric_parts WHERE actor_id=?')->execute([$row['id']]);
                    $this->recordError('INCONSISTENT_COUNTS');
                    $c=[];
                }
                if($this->validCounts($c)){
                    $this->save($row,$u,$c,$start,$end);
                    ++$stats['attempted'];++$stats['updated'];
                    continue;
                }
                // A resolved identity is useful even if a contribution field timed out.
                $this->persistProfile((int)$row['id'],$u);
                $row['resolved']=$u;
            }
            if(isset($missingIdentities[(int)$row['id']]) && !isset($row['resolved'])){
                $this->resolveRequired((int)$row['id']);
            }
            $failed[]=$row;
        }
        if(isset($result['_retry_at']))throw new RateLimit((int)$result['_retry_at']);
        if($global!==null)throw $global;
        if (isset($data['rateLimit']['remaining']) && $data['rateLimit']['remaining'] < 5) {
            throw new RateLimit(max(time()+60,(int)strtotime($data['rateLimit']['resetAt']??'')+1));
        }
        if(count($rows)>1 && count($failed)===count($rows))++$this->splitQueries;
        foreach($failed as $row){
            if($retryMode && time()<$deadline && $this->single($row,$start,$end,$deadline)){
                ++$stats['updated'];
            }else{
                $this->defer($row);
                ++$stats['deferred'];
            }
            ++$stats['attempted'];
        }
    }

    private function validCounts(mixed $c): bool
    {
        return is_array($c) && is_int($c['totalCommitContributions'] ?? null)
            && is_int($c['restrictedContributionsCount'] ?? null)
            && is_int($c['contributionCalendar']['totalContributions'] ?? null)
            && $c['totalCommitContributions'] >= 0 && $c['restrictedContributionsCount'] >= 0
            && $c['restrictedContributionsCount'] <= $c['contributionCalendar']['totalContributions'];
    }

    private function single(array $row, string $start, string $end,int $deadline): bool
    {
        // Resolve renamed accounts by immutable ID, then fetch expensive metrics separately.
        try {
            if(time()>=$deadline)return false;
            $u=$row['resolved']??null;
            if($u===null){
                if((int)$this->db->meta('rest_retry_at','0')>time())return false;
                try{
                    $u=$this->http->github('user/'.(int)$row['id']);
                }catch(RuntimeException $e){
                    if(preg_match('/^GitHub HTTP (404|410)$/D',$e->getMessage())){
                        // A verified immutable-ID lookup failed. Preserve the
                        // account and last sample, but do not hammer it hourly.
                        $stmt=$this->db->pdo->prepare('UPDATE actors SET next_attempt=MAX(next_attempt,CAST(? AS INTEGER)) WHERE id=?');
                        $stmt->execute([time()+30*86400,$row['id']]);
                        ++$this->identityCooldowns;
                        $this->resolveRequired((int)$row['id']);
                        return false;
                    }
                    throw $e;
                }
            }
            if ((int) ($u['databaseId'] ?? $u['id'] ?? 0) !== (int) $row['id'] || !isset($u['login'])) {
                return false;
            }
            $this->persistProfile((int)$row['id'],$u);
            // If a provider omitted its opaque ID, the verified REST login
            // still clears the obsolete-identity marker.
            $this->db->pdo->prepare('UPDATE actor_nodes SET resolve_required=0 WHERE actor_id=?')->execute([$row['id']]);
            $login = json_encode($u['login'], JSON_THROW_ON_ERROR);
            $node=$this->nodeInfo((int)$row['id'])['node_id'];
            $prefix=$node!==null?'query{user:node(id:'.json_encode($node,JSON_THROW_ON_ERROR).'){... on User{databaseId contributionsCollection(from:"'.$start.'",to:"'.$end.'"){'
                :'query{user(login:'.$login.'){databaseId contributionsCollection(from:"'.$start.'",to:"'.$end.'"){';
            $suffix=$node!==null?'}}}}':'}}}';
            $counts=$this->parts((int)$row['id'],$start,$end);
            $this->cachedFields+=count($counts);
            foreach ($this->missingFields($counts) as $field) {
                if(time()>=$deadline)return false;
                $r=$this->queryRaw($prefix.$field.$suffix);
                $result=$r['data']['user']??null;
                $identityOk=is_array($result)&&(int)($result['databaseId']??0)===(int)$row['id'];
                if($identityOk && is_array($result['contributionsCollection']??null)){
                    $counts=$this->retainParts((int)$row['id'],$start,$end,$result['contributionsCollection']);
                }
                foreach($r['errors']??[] as $error)$this->recordError((string)($error['type']??'UNKNOWN'));
                if(isset($r['_retry_at']))throw new RateLimit((int)$r['_retry_at']);
                foreach($r['errors']??[] as $error){
                    if(($error['type']??'')==='RATE_LIMITED')throw new RateLimit(time()+60);
                    if(($error['type']??'')==='FORBIDDEN' && empty($error['path']))throw new RuntimeException('GraphQL global permission error');
                }
                if(!$identityOk)return false;
                // A missing scalar does not invalidate other independently obtainable fields.
                // Continue within the retry budget; retain each validated value immediately.
            }
            if (!$this->validCounts($counts)) {
                return false;
            }
            $this->save($row,$u,$counts,$start,$end);
            return true;
        } catch (RateLimit $e) {
            if($e->resource==='rest'){
                $this->db->setMeta('rest_retry_at',(string)$e->retryAt);
                return false;
            }
            throw $e;
        } catch (\Throwable $e) {
            if (preg_match('/HTTP (401|403|429)|GraphQL global permission error/', $e->getMessage())) {
                throw $e;
            }
            return false;
        }
    }

    private function defer(array $row): void
    {
        $failures = min(20,(int) $row['failures']+1);
        $stmt = $this->db->pdo->prepare('UPDATE actors SET failures=?,next_attempt=MAX(next_attempt,CAST(? AS INTEGER)),status=? WHERE id=?');
        $stmt->execute([$failures,time()+min(604800,300*(2**min(11,$failures))), 'retry', $row['id']]);
    }

    private function save(array $row,array $user,array $counts,string $start,string $end): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $commits = $counts['totalCommitContributions'];
        $all = $counts['contributionCalendar']['totalContributions'];
        $public = $all - $counts['restrictedContributionsCount'];
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $this->persistProfile((int)$row['id'],$user);
            $s=$pdo->prepare('UPDATE actors SET metrics_at=?,next_attempt=0,failures=0,commits=?,contributions=?,all_contributions=?,status=?,window_start=?,window_end=? WHERE id=?');
            $s->execute([$now,$commits,$public,$all,'ok',$start,$end,$row['id']]);
            $pdo->prepare('DELETE FROM metric_parts WHERE actor_id=?')->execute([$row['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
