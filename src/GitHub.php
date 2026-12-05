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

    public function refresh(int $limit, int $seconds = 240): array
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
        $now=time();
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
        $retryRows=$pdo->query('SELECT id,login,bot,failures FROM actors WHERE '.$condition.' AND failures>0 ORDER BY next_attempt,id LIMIT '.$limit)->fetchAll();
        $normalLimit=$retryRows ? max(0,$limit-$retryLimit) : $limit;
        $condition.=' AND failures=0';
        $select='SELECT id,login,bot,failures FROM actors WHERE '.$condition;
        $recent=$pdo->query($select.' AND metrics_at IS NULL AND seen_at > '.$pdo->quote(gmdate('Y-m-d',$now-7*86400))." AND seen_at>'1970-01-01T00:00:00Z' ORDER BY seen_at DESC,id LIMIT ".(int)ceil($normalLimit*0.25))->fetchAll();
        $active=$pdo->query('SELECT a.id,a.login,a.bot,a.failures FROM rolling r JOIN actors a ON a.id=r.actor_id WHERE a.next_attempt <= '.$now.' AND a.failures=0 AND a.metrics_at IS NULL ORDER BY r.score DESC,r.actor_id LIMIT '.(int)ceil($normalLimit*0.30))->fetchAll();
        $stale=$pdo->query($select.' AND metrics_at IS NOT NULL ORDER BY metrics_at,id LIMIT '.(int)ceil($normalLimit*0.10))->fetchAll();
        // Avoid sorting the entire unmeasured population by COALESCE(metrics_at).
        $old=$pdo->query($select.' AND metrics_at IS NULL ORDER BY id LIMIT '.$normalLimit)->fetchAll();
        if(count($old)<$normalLimit){
            $extra=$pdo->query($select.' AND metrics_at IS NOT NULL ORDER BY metrics_at,id LIMIT '.$normalLimit)->fetchAll();
            $stale=array_slice($extra,0,$normalLimit);
        }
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
        $this->queries=0;$this->querySeconds=0;$this->splitQueries=0;$this->consecutiveFailures=0;$this->cachedFields=0;$this->errors=[];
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
                    $batch=array_slice($heavy,$heavyOffset,2);$heavyOffset+=count($batch);
                }else{
                    $batch=array_slice($normal,$offset,$this->batchSize);$offset+=count($batch);
                }
                $before=$this->splitQueries;
                $t=microtime(true);
                $this->batch($batch,$start,$end,$stats,$normalDeadline);
                $elapsed=microtime(true)-$t;
                if(!$isHeavy){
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
            foreach(array_slice($retryRows,0,min($retryCount,max(0,$limit-$stats['attempted']))) as $row){
                if(time()>=$retryDeadline)break;
                $attempted=$stats['attempted'];$updated=$stats['updated'];
                $sample=$pdo->prepare('SELECT window_start,window_end FROM metric_parts WHERE actor_id=? AND window_end>=? AND window_end<=?');
                $sample->execute([$row['id'],$cutoff,$end]);
                $window=$sample->fetch();
                $this->batch([$row],$window['window_start']??$start,$window['window_end']??$end,$stats,$retryDeadline,true);
                $stats['retry_attempted']+=$stats['attempted']-$attempted;
                $stats['retry_updated']+=$stats['updated']-$updated;
            }
            $this->db->setMeta('graphql_retry_at','0');
        }catch(RateLimit $e){
            $this->db->setMeta('graphql_retry_at',(string)$e->retryAt);
            $stats['retry_at']=gmdate('c',$e->retryAt);
        }finally{
            $this->db->setMeta('graphql_batch_v3',(string)$this->batchSize);
            $stats+=['elapsed_seconds'=>round(microtime(true)-$started,2),'graphql_requests'=>$this->queries,'graphql_seconds'=>round($this->querySeconds,2),'split_queries'=>$this->splitQueries,'next_batch'=>$this->batchSize,'cached_fields_reused'=>$this->cachedFields,'errors'=>$this->errors];
            if($this->http instanceof Http)$stats['http']=$this->http->telemetry();
            $this->db->setMeta('last_refresh',json_encode($stats,JSON_THROW_ON_ERROR));
        }
        return $stats;
    }

    private function batch(array $rows, string $start, string $end, array &$stats, int $deadline, bool $retryMode=false): void
    {
        if (!$rows || time() >= $deadline) {
            return;
        }
        $fields = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $login = json_encode($row['login'], JSON_THROW_ON_ERROR);
            $parts=$this->parts($id,$start,$end);
            $this->cachedFields+=count($parts);
            $missing=$this->missingFields($parts);
            $fields[]='u'.$id.':user(login:'.$login.'){databaseId login location'.($missing?' contributionsCollection(from:"'.$start.'",to:"'.$end.'"){'.implode(' ',$missing).'}':'').'}';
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
        $global=null;
        foreach ($result['errors'] ?? [] as $error) {
            $type=(string)($error['type']??'UNKNOWN');
            $this->recordError($type);
            if(in_array($type,['RATE_LIMITED','FORBIDDEN'],true)&&empty($error['path'])){
                $global=$type==='RATE_LIMITED'
                    ?new RateLimit(max(time()+60,(int)($result['_retry_at']??0)))
                    :new RuntimeException('GraphQL global permission error');
            }
        }
        $data = $result['data'] ?? [];
        $failed = [];
        foreach ($rows as $row) {
            $u = $data['u'.$row['id']] ?? null;
            if(is_array($u) && (int)($u['databaseId']??0)===(int)$row['id'] && isset($u['login'])){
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
                $pdo=$this->db->pdo;
                $stmt=$pdo->prepare('UPDATE actors SET login=?,country=?,profile_at=? WHERE id=?');
                $stmt->execute([$u['login'],Country::resolve($u['location']??null),gmdate('Y-m-d\TH:i:s\Z'),$row['id']]);
                $row['resolved']=$u;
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
                $u=$this->http->github('user/'.(int)$row['id']);
            }
            if ((int) ($u['id'] ?? $u['databaseId'] ?? 0) !== (int) $row['id'] || !isset($u['login'])) {
                return false;
            }
            $stmt = $this->db->pdo->prepare('UPDATE actors SET login=?,country=?,profile_at=?,bot=MAX(bot,?) WHERE id=?');
            $stmt->execute([$u['login'],Country::resolve($u['location'] ?? null),gmdate('Y-m-d\TH:i:s\Z'),
                (int) (($u['type'] ?? '') === 'Bot'),$row['id']]);
            $login = json_encode($u['login'], JSON_THROW_ON_ERROR);
            $prefix = 'query{user(login:'.$login.'){databaseId contributionsCollection(from:"'.$start.'",to:"'.$end.'"){';
            $counts=$this->parts((int)$row['id'],$start,$end);
            $this->cachedFields+=count($counts);
            foreach ($this->missingFields($counts) as $field) {
                if(time()>=$deadline)return false;
                $r=$this->queryRaw($prefix.$field.'}}}');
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
        $stmt = $this->db->pdo->prepare('UPDATE actors SET failures=?,next_attempt=?,status=? WHERE id=?');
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
            $s = $pdo->prepare('UPDATE actors SET login=?,country=?,profile_at=?,metrics_at=?,next_attempt=0,failures=0,commits=?,contributions=?,all_contributions=?,status=?,window_start=?,window_end=? WHERE id=?');
            $s->execute([$user['login'],Country::resolve($user['location'] ?? null),$now,$now,$commits,$public,$all,'ok',$start,$end,$row['id']]);
            $pdo->prepare('DELETE FROM metric_parts WHERE actor_id=?')->execute([$row['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
