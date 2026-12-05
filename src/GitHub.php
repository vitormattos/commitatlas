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

    public function __construct(private readonly Database $db, private readonly GitHubApi $http) {}

    private function query(array $fields): array
    {
        ++$this->queries;
        $start=microtime(true);
        try {
            return $this->http->github('graphql',['query'=>'query{rateLimit{remaining resetAt} '.implode(' ',$fields).'}']);
        } finally {
            $this->querySeconds+=microtime(true)-$start;
        }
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
        $condition = 'next_attempt <= ' . time() . ' AND (metrics_at IS NULL OR metrics_at < ' . $pdo->quote($cutoff) . ')';
        $retryLimit=max(1,(int)ceil($limit*0.20));
        $retryRows=$pdo->query('SELECT id,login,bot,failures FROM actors WHERE '.$condition.' AND failures>0 ORDER BY next_attempt,id LIMIT '.$limit)->fetchAll();
        $normalLimit=$retryRows ? max(0,$limit-$retryLimit) : $limit;
        $condition.=' AND failures=0';
        $select = 'SELECT id,login,bot,failures FROM actors WHERE '.$condition;
        $recent = $pdo->query($select.' AND metrics_at IS NULL AND seen_at > '.$pdo->quote(gmdate('Y-m-d',time()-7*86400)).' ORDER BY seen_at DESC,id LIMIT '.(int)ceil($normalLimit*0.25))->fetchAll();
        $active = $pdo->query('SELECT a.id,a.login,a.bot,a.failures FROM rolling r JOIN actors a ON a.id=r.actor_id WHERE a.next_attempt <= '.time().' AND a.failures=0 AND a.metrics_at IS NULL ORDER BY r.score DESC,r.actor_id LIMIT '.(int)ceil($normalLimit*0.30))->fetchAll();
        $stale = $pdo->query($select.' AND metrics_at IS NOT NULL ORDER BY metrics_at,id LIMIT '.(int)ceil($normalLimit*0.20))->fetchAll();
        $old = $pdo->query($select." ORDER BY COALESCE(metrics_at,''),id LIMIT ".$normalLimit)->fetchAll();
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
        $this->batchSize=max(4,min($this->batchMaximum,(int)$this->db->meta('graphql_batch_v2','12')));
        $this->queries=0;$this->querySeconds=0;$this->splitQueries=0;$this->consecutiveFailures=0;
        $started=microtime(true);
        $rows=array_values($rows);
        $retryBudget=$retryRows && $rows ? max(1,(int)floor($seconds*0.20)) : $seconds;
        $normalDeadline=$retryRows && $rows ? $deadline-$retryBudget : $deadline;
        $stats['retry_attempted']=0;
        $stats['retry_updated']=0;
        try{
            for($offset=0;$offset<count($rows) && time()<$normalDeadline;){
                $batch=array_slice($rows,$offset,$this->batchSize);
                $offset+=count($batch);
                $before=$this->splitQueries;
                $t=microtime(true);
                $this->batch($batch,$start,$end,$stats,$normalDeadline);
                $elapsed=microtime(true)-$t;
                // AIMD: grow on fast requests; shrink on whole-batch failures or high latency.
                if($this->splitQueries>$before || $elapsed>9.5){
                    $this->batchSize=max(4,intdiv($this->batchSize,2));
                }elseif($elapsed<4.0 && count($batch)===$this->batchSize){
                    $this->batchSize=min($this->batchMaximum,$this->batchSize+2);
                }
            }
            // Never let expensive alias recovery consume the normal discovery lane.
            // Existing failures are eligible independently and receive a bounded share.
            $retryDeadline=min($deadline,time()+$retryBudget);
            $retryCount=$rows ? $retryLimit : $limit;
            foreach(array_slice($retryRows,0,min($retryCount,max(0,$limit-$stats['attempted']))) as $row){
                if(time()>=$retryDeadline)break;
                $attempted=$stats['attempted'];$updated=$stats['updated'];
                $this->batch([$row],$start,$end,$stats,$retryDeadline,true);
                $stats['retry_attempted']+=$stats['attempted']-$attempted;
                $stats['retry_updated']+=$stats['updated']-$updated;
            }
            $this->db->setMeta('graphql_retry_at','0');
        }catch(RateLimit $e){
            $this->db->setMeta('graphql_retry_at',(string)$e->retryAt);
            $stats['retry_at']=gmdate('c',$e->retryAt);
        }finally{
            $this->db->setMeta('graphql_batch_v2',(string)$this->batchSize);
            $stats+=['elapsed_seconds'=>round(microtime(true)-$started,2),'graphql_requests'=>$this->queries,'graphql_seconds'=>round($this->querySeconds,2),'split_queries'=>$this->splitQueries,'next_batch'=>$this->batchSize];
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
            $fields[] = 'u'.$id.':user(login:'.$login.'){databaseId login location contributionsCollection(from:"'.$start.'",to:"'.$end.'"){totalCommitContributions restrictedContributionsCount contributionCalendar{totalContributions}}}';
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
        foreach ($result['errors'] ?? [] as $error) {
            if (in_array($error['type'] ?? '', ['RATE_LIMITED','FORBIDDEN'], true) && empty($error['path'])) {
                if ($error['type']==='RATE_LIMITED')throw new RateLimit(time()+60);
                throw new RuntimeException('GraphQL global permission error');
            }
        }
        $data = $result['data'] ?? [];
        $failed = [];
        foreach ($rows as $row) {
            $u = $data['u'.$row['id']] ?? null;
            $c = $u['contributionsCollection'] ?? null;
            if (is_array($u) && (int) ($u['databaseId'] ?? 0) === (int) $row['id']
                && $this->validCounts($c)) {
                $this->save($row, $u, $c, $start, $end);
                ++$stats['attempted'];
                ++$stats['updated'];
            } else {
                $failed[] = $row;
            }
        }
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
            if(time()>=$deadline || (int)$this->db->meta('rest_retry_at','0')>time())return false;
            $u = $this->http->github('user/' . (int) $row['id']);
            if ((int) ($u['id'] ?? 0) !== (int) $row['id'] || !isset($u['login'])) {
                return false;
            }
            $stmt = $this->db->pdo->prepare('UPDATE actors SET login=?,country=?,profile_at=?,bot=MAX(bot,?) WHERE id=?');
            $stmt->execute([$u['login'],Country::resolve($u['location'] ?? null),gmdate('Y-m-d\TH:i:s\Z'),
                (int) (($u['type'] ?? '') === 'Bot'),$row['id']]);
            $login = json_encode($u['login'], JSON_THROW_ON_ERROR);
            $prefix = 'query{user(login:'.$login.'){databaseId contributionsCollection(from:"'.$start.'",to:"'.$end.'"){';
            $counts = [];
            foreach (['totalCommitContributions','restrictedContributionsCount','contributionCalendar{totalContributions}'] as $field) {
                if(time()>=$deadline)return false;
                $r = $this->http->github('graphql',['query'=>$prefix.$field.'}}}']);
                $result = $r['data']['user'] ?? null;
                if ((int) ($result['databaseId'] ?? 0) !== (int) $row['id'] || !is_array($result['contributionsCollection'] ?? null)) {
                    return false;
                }
                $counts += $result['contributionsCollection'];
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
            if (preg_match('/HTTP (401|403|429)/', $e->getMessage())) {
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
            $s = $pdo->prepare('INSERT INTO snapshots VALUES (?,?,?,?,?,?,?) ON CONFLICT(actor_id,day) DO UPDATE SET commits=excluded.commits,contributions=excluded.contributions,all_contributions=excluded.all_contributions,window_start=excluded.window_start,window_end=excluded.window_end');
            $s->execute([$row['id'],substr($now,0,10),$commits,$public,$all,$start,$end]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
