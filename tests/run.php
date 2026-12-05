<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use CommitAtlas\{Archive,ArchiveRunner,BulkImport,Country,Database,Delta,Exporter,GitHub,GitHubApi,Http,Reconcile,ReviewRepair};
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
    $manifestDate=new DateTimeImmutable('2026-12-05T07:00:00Z');
    $validManifest=['hour_utc'=>'2026-12-05-07','compressed_bytes'=>413249760,'event_count'=>629740,'sha256'=>str_repeat('a',64)];
    check(Archive::validManifest($validManifest,$manifestDate),'OpenDigger zero-padded hour accepted');
    $validManifest['hour_utc']='2026-12-05-7';
    check(Archive::validManifest($validManifest,$manifestDate),'Unpadded hour accepted');
    $validManifest['hour_utc']='2026-12-05-08';
    check(!Archive::validManifest($validManifest,$manifestDate),'Wrong hour rejected');
    // Reconstruct a legacy hour exactly, then union it with a richer source.
    $repairBase=new Database(':memory:');
    $repairHour='2026-12-05T08:00:00Z';
    $original=$dir.'/original.gz';
    $mirror=$dir.'/mirror.gz';
    $event=static fn(int $eid,int $id,string $type)=>json_encode(['id'=>(string)$eid,'actor'=>['id'=>$id,'login'=>'repair-'.$id],'created_at'=>$date,'type'=>$type,'payload'=>['action'=>'opened']])."\n";
    $f=gzopen($original,'wb');gzwrite($f,$event(1,11,'PushEvent'));gzwrite($f,rtrim($event(2,12,'IssuesEvent'),"\n"));gzclose($f);
    $f=gzopen($mirror,'wb');gzwrite($f,$event(1,11,'PushEvent'));gzwrite($f,$event(3,11,'PullRequestEvent'));gzwrite($f,$event(4,13,'PushEvent'));gzclose($f);
    $oldArchive=new Archive($repairBase,new Http());
    $oldArchive->ingest($repairHour,'gharchive',$original,null,true);
    $repairBase->pdo->prepare('DELETE FROM archive_stats WHERE hour=?')->execute([$repairHour]);
    // Another hour must remain unchanged, including the same actor/day.
    $oldArchive->ingest('2026-12-05T09:00:00Z','gharchive',$original);
    $repairBase->pdo->exec("UPDATE actors SET commits=999,metrics_at='2026-12-05' WHERE id=11");
    $meta=Reconcile::next($repairBase);
    check($meta!==null && $meta['hour']===$repairHour,'Only original legacy hours selected');
    $repairDir=$dir.'/repair';mkdir($repairDir);
    $mirrorManifest=['sha256'=>hash_file('sha256',$mirror),'compressed_bytes'=>filesize($mirror),'event_count'=>3];
    $prepared=Reconcile::prepareFiles($repairBase,$meta,$repairDir,$original,$mirror,$mirrorManifest);
    check($prepared['union_events']===4,'Mirror overlap deduplicated and original-only event retained');
    $applied=Reconcile::apply($repairBase,$repairDir);
    check($applied['reconciled'] && $applied['original_events']===2,'Legacy hour replaced transactionally');
    check((int)$repairBase->pdo->query('SELECT SUM(events) FROM daily')->fetchColumn()===6,'Other hours and all union events preserved');
    check((int)$repairBase->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===6,'Rolling counts reconciled');
    check((int)$repairBase->pdo->query('SELECT commits FROM actors WHERE id=11')->fetchColumn()===999,'GraphQL metrics preserved');
    check((int)$repairBase->pdo->query('SELECT COUNT(*) FROM archive_reconciliations')->fetchColumn()===1,'Both original source checksums retained');
    check(Reconcile::next($repairBase)===null,'Repaired hour excluded from future repair');
    try{Reconcile::apply($repairBase,$repairDir);throw new LogicException('Replay accepted');}catch(RuntimeException){}
    check((int)$repairBase->pdo->query('SELECT SUM(events) FROM daily')->fetchColumn()===6,'Replay cannot double-count');
    $reviewDb=new Database(':memory:');
    $reviewFile=$dir.'/reviews.gz';
    $f=gzopen($reviewFile,'wb');
    foreach(['created','created','submitted','updated'] as $action){
        gzwrite($f,json_encode(['id'=>$action,'actor'=>['id'=>555,'login'=>'reviewer'],'created_at'=>$date,'type'=>'PullRequestReviewEvent','payload'=>['action'=>$action]])."\n");
    }
    gzclose($f);
    (new Archive($reviewDb,new Http()))->ingest($hour,'fixture',$reviewFile,null,true);
    check((int)$reviewDb->pdo->query('SELECT reviews FROM daily')->fetchColumn()===1,'Old classifier only counted submitted');
    $h=$reviewDb->pdo->query('SELECT *,1 AS legacy FROM hours')->fetch();
    $pkg=ReviewRepair::scan($h,[$reviewFile]);
    check(ReviewRepair::apply($reviewDb,$pkg)===1,'One-time repair adds only previously missing review');
    check((int)$reviewDb->pdo->query('SELECT reviews FROM rolling')->fetchColumn()===2,'Rolling review count corrected');
    check(ReviewRepair::apply($reviewDb,$pkg)===0,'Review repair cannot be applied twice');
    $modern=new Database(':memory:');
    (new Archive($modern,new Http()))->ingest($hour,'fixture',$reviewFile);
    check((int)$modern->pdo->query('SELECT reviews FROM daily')->fetchColumn()===2,'New classifier recognizes created and submitted but not updated');
    check((int)$modern->pdo->query('SELECT COUNT(*) FROM review_hours')->fetchColumn()===1,'New hours never need review replay');
    $gapDb=new Database(':memory:');
    $gapArchive=new Archive($gapDb,new Http());
    $latest=new DateTimeImmutable('2026-01-04T12:00:00Z');
    $first=$gapArchive->pendingHours($latest,27,3,1000);
    check(count($first)===27 && $first[26]==='2026-01-03T10:00:00Z','Discover gaps older than 24h');
    $groups=ArchiveRunner::partition(array_merge($first,[$first[0]]),2);
    check(count($groups)===2 && count(array_unique(array_merge(...$groups)))===27 && array_sum(array_map('count',$groups))===27,'Archive workers partition hours without overlap');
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
    check($m['regions']['world']['metrics']['events']['chunks']===1,'Multiple visible pages share one compressed chunk');
    check(count(json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/events/1.json.gz')),true))===260,'Every ranking row retained');
    check($m['metrics_known']===2,'Unknown counts are not zero');
    check($m['regions']['world']['metrics']['pushes']['positive_count']===1 && $m['regions']['world']['metrics']['pushes']['zero_count']===259,'Zero tail keeps all known zero values');
    $zeroRows=json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/zero/1.json.gz')),true);
    check(count($zeroRows)===260,'Shared rows contain each eligible account once');
    $idx=json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/zero-index.json.gz')),true);
    check($idx['pushes'][0]===[1,259] && $idx['reviews'][0]===[1,260],'Exact prefix counts for zero ranks');
    check($m['schema']===4 && $m['compression']==='gzip','Compressed schema');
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

    $compactDb=new Database(':memory:');
    $compactDb->actorStatement()->execute(['id'=>77,'login'=>'compact','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $compactDb->pdo->exec("INSERT INTO daily VALUES (77,'2000-01-01',100,50,10,5,0)");
    $compactDb->pdo->prepare('INSERT INTO daily VALUES (77,?,10,2,1,0,0)')->execute([gmdate('Y-m-d')]);
    $compactDb->pdo->exec('CREATE TABLE snapshots (id INTEGER)');
    $compactDb->pdo->exec("INSERT INTO snapshots VALUES(77)");
    $compactDb->pdo->exec("INSERT INTO hours VALUES ('2000-01-01T00:00:00Z','fixture',100,10,'old')");
    $compactDb->pdo->exec("CREATE INDEX actors_queue ON actors(next_attempt,metrics_at,seen_at)");
    $result=$compactDb->compact();
    check($result['expired_daily_rows']===1 && $result['expired_hours']===1,'Only expired archive data removed');
    check((int)$compactDb->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===10,'Compaction preserves exact rolling metrics');
    check((int)$compactDb->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('snapshots','actors_queue')")->fetchColumn()===0,'Obsolete snapshots and broad index removed');
    $freshDb=new Database(':memory:');
    foreach([[301,6,1,true],[302,10,1,false],[303,31,1,false],[304,89,0,false],[305,91,0,false],[306,8,1,true],[307,0,null,true]] as [$id,$age,$value,$active]){
        $sample=gmdate('Y-m-d\\TH:i:s\\Z',time()-$age*86400);
        $freshDb->actorStatement()->execute(['id'=>$id,'login'=>'age-'.$id,'bot'=>0,'seen'=>$active?$date:'1970-01-01T00:00:00Z','source'=>'fixture']);
        if($value!==null)$freshDb->pdo->prepare('UPDATE actors SET commits=?,contributions=?,all_contributions=?,metrics_at=?,window_end=? WHERE id=?')->execute([$value,$value,$value,$sample,$sample,$id]);
    }
    $freshMock=new class implements GitHubApi {
        public array $ids=[];
        public function github(string $path,?array $body=null):array{
            preg_match_all('/u(\\d+):user/',$body['query'],$matches);
            $data=['rateLimit'=>['remaining'=>100]];
            foreach($matches[1] as $id){
                $this->ids[]=(int)$id;
                $data['u'.$id]=['databaseId'=>(int)$id,'login'=>'age-'.$id,'location'=>'Brazil','contributionsCollection'=>['totalCommitContributions'=>1,'restrictedContributionsCount'=>0,'contributionCalendar'=>['totalContributions'=>1]]];
            }
            return ['data'=>$data];
        }
    };
    (new GitHub($freshDb,$freshMock))->refresh(10,20);
    sort($freshMock->ids);
    check($freshMock->ids===[303,305,306,307],'Age/activity cache refresh policy respects completed sample TTLs');
    $freshMock->ids=[];
    (new GitHub($freshDb,$freshMock))->refresh(10,20);
    check($freshMock->ids===[],'Immediate repeated cycle performs no GraphQL calls for completed cached samples');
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
    check((int)$graphDb->pdo->query('SELECT COUNT(*) FROM actors WHERE metrics_at IS NOT NULL')->fetchColumn()===4,'Latest samples including retained earlier sample');
    $partDb=new Database(':memory:');
    $partDb->actorStatement()->execute(['id'=>99,'login'=>'partial','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $partial=new class implements GitHubApi {
        public int $calls=0;
        public function github(string $path,?array $body=null):array{
            ++$this->calls;
            $query=$body['query'];
            if($this->calls===1){
                return ['data'=>['u99'=>['databaseId'=>99,'login'=>'partial','location'=>'Brazil','contributionsCollection'=>['totalCommitContributions'=>123]],'rateLimit'=>['remaining'=>100]]];
            }
            check(!str_contains($query,'totalCommitContributions'),'Cached commit field must not be re-requested');
            return ['data'=>['u99'=>['databaseId'=>99,'login'=>'partial','location'=>'Brazil','contributionsCollection'=>['restrictedContributionsCount'=>5,'contributionCalendar'=>['totalContributions'=>150]]],'rateLimit'=>['remaining'=>100]]];
        }
    };
    (new GitHub($partDb,$partial))->refresh(1,20);
    check((int)$partDb->pdo->query('SELECT commits FROM metric_parts WHERE actor_id=99')->fetchColumn()===123,'Partial result persisted');
    $partDb->pdo->exec('UPDATE actors SET next_attempt=0 WHERE id=99');
    $partStats=(new GitHub($partDb,$partial))->refresh(1,20);
    check($partStats['updated']===1 && $partStats['cached_fields_reused']===1 && $partial->calls===2,'Only missing fields fetched on next cycle');
    check((int)$partDb->pdo->query('SELECT contributions FROM actors WHERE id=99')->fetchColumn()===145,'Exact public metric reconstructed in same window');
    check((int)$partDb->pdo->query('SELECT COUNT(*) FROM metric_parts')->fetchColumn()===0,'Complete metric clears partial cache');
    $fallbackDb=new Database(':memory:');
    $fallbackDb->actorStatement()->execute(['id'=>200,'login'=>'fallback','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $fallbackDb->pdo->exec('UPDATE actors SET failures=1,next_attempt=0 WHERE id=200');
    $fallback=new class implements GitHubApi {
        public array $queries=[];
        public function github(string $path,?array $body=null):array{
            if($path==='user/200')return ['id'=>200,'login'=>'fallback','location'=>'Brazil','type'=>'User'];
            $query=$body['query'];$this->queries[]=$query;
            if(str_contains($query,'u200:user')){
                if(count($this->queries)>1){
                    check(!str_contains($query,'restrictedContributionsCount')&&!str_contains($query,'contributionCalendar'),'Fallback must reuse both successful fields');
                    return ['data'=>['u200'=>['databaseId'=>200,'login'=>'fallback','location'=>'Brazil','contributionsCollection'=>['totalCommitContributions'=>123]],'rateLimit'=>['remaining'=>100]]];
                }
                return ['data'=>['u200'=>null,'rateLimit'=>['remaining'=>100]]];
            }
            $c=str_contains($query,'totalCommitContributions')?['totalCommitContributions'=>null]:(str_contains($query,'restrictedContributionsCount')?['restrictedContributionsCount'=>5]:['contributionCalendar'=>['totalContributions'=>150]]);
            return ['data'=>['user'=>['databaseId'=>200,'contributionsCollection'=>$c]]];
        }
    };
    $fs=(new GitHub($fallbackDb,$fallback))->refresh(1,20);
    check($fs['deferred']===1 && $fs['graphql_requests']===4,'Failed scalar does not block other independent scalar queries');
    $cached=$fallbackDb->pdo->query('SELECT commits,restricted,calendar FROM metric_parts WHERE actor_id=200')->fetch();
    check($cached['commits']===null && (int)$cached['restricted']===5 && (int)$cached['calendar']===150,'Successful fallback fields survive failed scalar');
    $fallbackDb->pdo->exec('UPDATE actors SET next_attempt=0 WHERE id=200');
    $fs=(new GitHub($fallbackDb,$fallback))->refresh(1,20);
    check($fs['updated']===1 && $fs['cached_fields_reused']===2,'Only failed field is needed on next retry');
    $mergeBase=new Database(':memory:');
    $mergeBase->actorStatement()->execute(['id'=>1,'login'=>'old','bot'=>0,'seen'=>'1970-01-01T00:00:00Z','source'=>'fixture']);
    $mergeBase->pdo->exec("UPDATE actors SET commits=123,metrics_at='2026-01-01' WHERE id=1");
    $mergeBase->suppress([2]);
    $planPath=$dir.'/plan.sqlite';
    (new Archive($mergeBase,new Http()))->deferHour($hour);
    Delta::plan($mergeBase,$planPath);
    $planDb=new Database($planPath);
    check((int)$planDb->pdo->query('SELECT COUNT(*) FROM actors')->fetchColumn()===0,'Archive plan carries no full actor history');
    check((int)$planDb->pdo->query('SELECT COUNT(*) FROM suppressed')->fetchColumn()===1,'Archive plan retains suppression');
    check((int)$planDb->pdo->query('SELECT COUNT(*) FROM archive_failures')->fetchColumn()===1,'Archive plan retains failure cooldowns');
    unset($planDb);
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
    $partialLimitDb=new Database(':memory:');
    foreach([101,102] as $id)$partialLimitDb->actorStatement()->execute(['id'=>$id,'login'=>'limited-'.$id,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $partLimit=new class implements GitHubApi {
        public int $calls=0;
        public function github(string $path,?array $body=null):array{
            ++$this->calls;
            return ['data'=>['u101'=>['databaseId'=>101,'login'=>'limited-101','location'=>'Brazil','contributionsCollection'=>['totalCommitContributions'=>999,'restrictedContributionsCount'=>2,'contributionCalendar'=>['totalContributions'=>1002]]]],'errors'=>[['type'=>'RATE_LIMITED']],'_retry_at'=>time()+300];
        }
    };
    $limitedClient=new GitHub($partialLimitDb,$partLimit);
    $ls=$limitedClient->refresh(2,20);
    $limitedClient->refresh(2,20);
    check($ls['updated']===1 && $partLimit->calls===1,'Persist partial successes before global rate-limit cooldown');
    check($partialLimitDb->pdo->query('SELECT status FROM actors WHERE id=102')->fetchColumn()==='pending','Global limit does not penalize remaining users');
    echo "All collector, coverage, ranking, pagination, privacy and GraphQL resilience tests passed.\n";

} finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $p){$p->isDir()?rmdir($p->getPathname()):unlink($p->getPathname());}rmdir($dir);
}
