<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use CommitAtlas\{Archive,BulkImport,Country,Database,Delta,Exporter,GitHub,GitHubApi,Http};
function check(bool $value,string $message):void { if(!$value)throw new RuntimeException($message); }
$db=new Database(':memory:');
$archive=new Archive($db,new Http());
$dir=sys_get_temp_dir().'/atlas-test-'.bin2hex(random_bytes(6));
mkdir($dir);
try {
    $file=$dir.'/fixture.gz';
    $f=gzopen($file,'wb');
    $date=gmdate('Y-m-d\TH:i:s\Z');
    $make=static fn(int $id,string $login,string $type)=>json_encode(['id'=>(string)$id,'actor'=>['id'=>$id,'login'=>$login],'created_at'=>$date,'type'=>$type,'payload'=>['action'=>'opened']])."\n";
    gzwrite($f,$make(1,'zero-followers','PushEvent'));
    gzwrite($f,$make(1,'zero-followers','PushEvent'));
    gzwrite($f,$make(2,'robot[bot]','PullRequestEvent'));
    gzclose($f);
    $hour=gmdate('Y-m-d\TH:00:00\Z');
    check($archive->ingest($hour,'fixture',$file)===2,'Archive duplicate handling');
    check($archive->ingest($hour,'fixture',$file)===0,'Replay must be idempotent');
    check((int)$db->pdo->query('SELECT SUM(events) FROM daily')->fetchColumn()===2,'Event counts');
    $bad=$dir.'/bad.gz';file_put_contents($bad,'broken');
    try{$archive->ingest('2000-01-01T00:00:00Z','fixture',$bad);throw new LogicException('Truncated archive accepted');}catch(RuntimeException){}
    check(!$archive->hasHour('2000-01-01T00:00:00Z'),'No false checkpoint');
    $gapDb=new Database(':memory:');
    $gapArchive=new Archive($gapDb,new Http());
    $latest=new DateTimeImmutable('2026-01-04T12:00:00Z');
    $first=$gapArchive->pendingHours($latest,27,3,1000);
    check(count($first)===27 && $first[26]==='2026-01-03T10:00:00Z','Discover gaps older than 24h');
    $gapArchive->deferHour($first[0],1000);
    check($gapArchive->pendingHours($latest,1,3,1001)[0]===$first[1],'Failed hour must not block later work');
    check($gapArchive->pendingHours($latest,1,3,2000)[0]===$first[0],'Failed hour becomes eligible again');
    $stmt=$db->actorStatement();
    for($i=3;$i<=260;++$i)$stmt->execute(['id'=>$i,'login'=>'user-'.$i,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $db->pdo->exec("UPDATE actors SET country='BR',commits=50000,contributions=60000,all_contributions=70000,metrics_at='2026-01-01',status='ok' WHERE id=1");
    $db->pdo->exec("UPDATE actors SET country='BR',commits=0,contributions=0,all_contributions=0,metrics_at='2026-01-01',status='ok' WHERE id=3");
    $m=(new Exporter($db))->write($dir.'/public');
    check($m['accounts']===260,'No fixed top N');
    check($m['regions']['world']['metrics']['events']['pages']===2,'Pagination beyond 200');
    check($m['metrics_known']===2,'Unknown counts are not zero');
    check($m['schema']===2 && $m['compression']==='gzip','Compressed schema');
    check($m['regions']['BR']['metrics']['commits']['count']===2,'Global and regional ranks agree');
    check((int)$db->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===2,'Rolling counter agrees with archive');
    $db->syncRolling(gmdate('Y-m-d',time()+86400));
    check((int)$db->pdo->query('SELECT COUNT(*) FROM rolling')->fetchColumn()===0,'Expired events removed from rolling totals');
    check((int)$db->pdo->query('SELECT SUM(events) FROM daily')->fetchColumn()===2,'Daily history retained');
    $db->syncRolling();
    $r=json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/commits/1.json.gz')),true);
    check($r[0][2]===50000 && $r[1][2]===0,'No activity ceiling; known zero retained');
    check(Country::resolve('Rio de Janeiro, Brazil')==='BR','Brazil location');
    check(Country::resolve('Glasgow, Scotland')==='GB','UK location');
    check(Country::resolve('Brazil, Germany')==='ZZ','Conflicting locations');
    check(Country::resolve('unknown')==='ZZ','Unknown location');
    $db->suppress([1]);
    $stmt->execute(['id'=>1,'login'=>'zero-followers','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    check((int)$db->pdo->query('SELECT COUNT(*) FROM actors WHERE id=1')->fetchColumn()===0,'Opt-out survives discovery');
    check((int)$db->pdo->query('SELECT COUNT(*) FROM daily WHERE actor_id=1')->fetchColumn()===0,'Opt-out cascades');

    $graphDb=new Database(':memory:');
    $graphActors=$graphDb->actorStatement();
    foreach([1=>'valid',2=>'expensive',3=>'old-login',4=>'unavailable'] as $id=>$login){
        $graphActors->execute(['id'=>$id,'login'=>$login,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    }
    // An inaccessible user with an earlier success must retain the previous count.
    $graphDb->pdo->exec("UPDATE actors SET commits=50000,contributions=51000,all_contributions=52000,metrics_at='2020-01-01',status='ok' WHERE id=4");
    $mock=new class implements GitHubApi {
        public array $calls=[];
        private function counts(int $id):array{
            return ['totalCommitContributions'=>$id*10000,'restrictedContributionsCount'=>10,'contributionCalendar'=>['totalContributions'=>$id*10000+100]];
        }
        public function github(string $path,?array $body=null):array{
            $this->calls[]=$path;
            if(str_starts_with($path,'user/')){
                $id=(int)substr($path,5);
                if($id===4)throw new RuntimeException('GitHub HTTP 404');
                return ['id'=>$id,'login'=>$id===3?'new-login':'expensive','location'=>'Brazil','type'=>'User'];
            }
            $q=$body['query'];
            if(str_contains($q,'rateLimit')){
                preg_match_all('/u(\d+):user/',$q,$matches);
                $data=['rateLimit'=>['remaining'=>100]];
                $errors=[];
                foreach($matches[1] as $id){
                    $id=(int)$id;
                    $data['u'.$id]=$id===1?['databaseId'=>1,'login'=>'valid','location'=>'Brazil','contributionsCollection'=>$this->counts(1)]:null;
                    if($id!==1)$errors[]=['type'=>'RESOURCE_LIMITS_EXCEEDED','path'=>['u'.$id]];
                }
                return ['data'=>$data,'errors'=>$errors];
            }
            $id=str_contains($q,'new-login')?3:2;
            $counts=$this->counts($id);
            $field=str_contains($q,'totalCommitContributions')?'totalCommitContributions':(str_contains($q,'restrictedContributionsCount')?'restrictedContributionsCount':'contributionCalendar');
            return ['data'=>['user'=>['databaseId'=>$id,'contributionsCollection'=>[$field=>$counts[$field]]]]];
        }
    };
    $result=(new GitHub($graphDb,$mock))->refresh(4,20);
    check($result['updated']===1 && $result['deferred']===3 && count($mock->calls)===1,'Partial results do not recursively block the normal lane');
    check((int)$graphDb->pdo->query('SELECT commits FROM actors WHERE id=4')->fetchColumn()===50000,'Deferred work retains previous data');
    $graphDb->pdo->exec('UPDATE actors SET next_attempt=0 WHERE failures>0');
    $result=(new GitHub($graphDb,$mock))->refresh(4,20);
    check($result['updated']===2 && $result['deferred']===1 && $result['retry_attempted']===3,'Dedicated retry lane recovers expensive and renamed users');
    $g=$graphDb->pdo->query('SELECT id,login,commits,contributions,status FROM actors ORDER BY id')->fetchAll();
    check($g[0]['commits']===10000 && $g[1]['commits']===20000 && $g[2]['login']==='new-login','Retry by immutable ID and split contribution fields');
    check($g[2]['contributions']===30090 && $g[3]['commits']===50000 && $g[3]['status']==='retry','Restricted aggregate and retention of stale metrics');
    check((int)$graphDb->pdo->query('SELECT COUNT(*) FROM snapshots')->fetchColumn()===3,'Only successful GraphQL samples produce snapshots');
    $mergeBase=new Database(':memory:');
    $mergeBase->actorStatement()->execute(['id'=>1,'login'=>'old','bot'=>0,'seen'=>'1970-01-01T00:00:00Z','source'=>'fixture']);
    $mergeBase->pdo->exec("UPDATE actors SET commits=123,metrics_at='2026-01-01' WHERE id=1");
    $mergeBase->suppress([2]);
    $deltaPath=$dir.'/delta.sqlite';
    $delta=Delta::create($mergeBase,$deltaPath,[$hour]);
    (new Archive($delta,new Http()))->ingest($hour,'fixture',$file);
    unset($delta);
    $merged=Delta::merge($mergeBase,$deltaPath);
    check($merged['merged_hours']===1 && $merged['accounts']===1,'Disjoint delta merge and suppression');
    check((int)$mergeBase->pdo->query('SELECT commits FROM actors WHERE id=1')->fetchColumn()===123,'Archive merge preserves GitHub counts');
    check((int)$mergeBase->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===1,'Delta rolling counts');
    try{Delta::merge($mergeBase,$deltaPath);throw new LogicException('Duplicate delta accepted');}catch(RuntimeException){}
    check((int)$mergeBase->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===1,'Duplicate delta cannot alter totals');
    $bulk=$dir.'/bulk.jsonl';
    file_put_contents($bulk,json_encode(['id'=>42,'login'=>'bulk-user','seen_at'=>'2026-01-01T00:00:00Z'])."\n");
    $import=new BulkImport($mergeBase);
    check($import->users($bulk,'bigquery')['rows']===1,'Bulk discovery');
    check($import->users($bulk,'bigquery')['already_imported']===true,'Bulk import idempotence');
    check(Http::retryAt(['retry-after'=>'120'],1000)===1120,'Retry-After respected');
    check(Http::retryAt(['retry-after'=>'120','x-ratelimit-remaining'=>'0','x-ratelimit-reset'=>'1500'],1000)===1501,'Longest mandatory cooldown respected');
    check(Country::resolve('Rio de Janeiro — Brazil')==='BR','Dash-separated public location');
    check(Country::resolve('Paris (France)')==='FR','Parenthesized public location');
    check(Http::retryAt(['x-ratelimit-remaining'=>'0','x-ratelimit-reset'=>'1300'],1000)===1301,'Primary reset respected');
    $limitDb=new Database(':memory:');
    $limitDb->actorStatement()->execute(['id'=>10,'login'=>'limited','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $limited=new class implements GitHubApi {
        public int $calls=0;
        public function github(string $path,?array $body=null):array{
            ++$this->calls;
            throw new CommitAtlas\RateLimit(time()+300);
        }
    };
    $client=new GitHub($limitDb,$limited);
    $client->refresh(10,10);
    $client->refresh(10,10);
    check($limited->calls===1,'Persisted cooldown prevents repeat request');
    check($limitDb->pdo->query('SELECT status FROM actors WHERE id=10')->fetchColumn()==='pending','Global rate limit does not penalize account');
    echo "All collector, coverage, ranking, pagination, privacy and GraphQL resilience tests passed.\n";

} finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $p){$p->isDir()?rmdir($p->getPathname()):unlink($p->getPathname());}rmdir($dir);
}
