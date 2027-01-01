<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use CommitAtlas\{Archive,ArchiveQuality,ArchiveRunner,AssetVersions,BulkImport,CheckpointJournal,Country,CycleBudget,DailyCodec,DailyPack,Database,Delta,Exporter,GeoDiscovery,GitHub,GitHubApi,Http,MetricsDelta,ProfileCodec,Publication,RankCodec,Reconcile,Recovery,ReviewRepair};
function check(bool $value,string $message):void { if(!$value)throw new RuntimeException($message); }
$db=new Database(':memory:');
$archive=new Archive($db,new Http());
$dir=sys_get_temp_dir().'/atlas-test-'.bin2hex(random_bytes(6));
mkdir($dir);
try {
    $file=$dir.'/fixture.gz';
    $f=gzopen($file,'wb');
    $date=gmdate('Y-m-d\TH:i:s\Z',time()-86400);
    $make=static fn(int $id,string $login,string $type)=>json_encode(['id'=>(string)$id,'actor'=>['id'=>$id,'login'=>$login],'created_at'=>$date,'type'=>$type,'payload'=>['action'=>'opened']])."\n";
    gzwrite($f,$make(1,'zero-followers','PushEvent'));
    gzwrite($f,$make(1,'zero-followers','PushEvent'));
    gzwrite($f,$make(2,'robot[bot]','PullRequestEvent'));
    gzclose($f);
    $hour=gmdate('Y-m-d\TH:00:00\Z',time()-86400);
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
    check($m['regions']['world']['metrics']['events']['chunks']===1 && $m['regions']['world']['metrics']['events']['zero_count']===258,'Observed events use shared zero tail');
    check(count(json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/events/1.json.gz')),true)[0])===2,'Positive event rows stored once');
    check($m['metrics_known']===2,'Unknown counts are not zero');
    check($m['regions']['world']['metrics']['pushes']['positive_count']===1 && $m['regions']['world']['metrics']['pushes']['zero_count']===259,'Zero tail keeps all known zero values');
    $zeroRows=json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/profiles/1.json.gz')),true);
    check($zeroRows[0]['n']===260 && count($zeroRows[1])===260,'Shared rows contain each eligible account once');
    $packedIds=array_values(unpack('V*',base64_decode($zeroRows[0]['u32'],true)));
    $expectedIds=array_map('intval',$db->pdo->query('SELECT id FROM actors ORDER BY login COLLATE NOCASE,id')->fetchAll(PDO::FETCH_COLUMN));
    check($packedIds===$expectedIds,'Packed uint32 account IDs preserve exact ordered identity');
    $idx=json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/zero-index.json.gz')),true);
    check($idx['pushes'][0]===[1,259] && $idx['reviews'][0]===[1,260],'Exact prefix counts for zero ranks');
    check($m['schema']===9 && $m['compression']==='gzip','Compressed schema');
    check($m['regions']['BR']['metrics']['commits']['count']===2,'Global and regional ranks agree');
    check((int)$db->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===2,'Rolling counter agrees with archive');
    $db->syncRolling(gmdate('Y-m-d',time()+86400));
    check((int)$db->pdo->query('SELECT COUNT(*) FROM rolling')->fetchColumn()===0,'Expired events removed from rolling totals');
    check((int)$db->pdo->query('SELECT SUM(events) FROM daily')->fetchColumn()===2,'Daily history retained');
    $db->syncRolling();
    $r=json_decode(gzdecode(file_get_contents($dir.'/public/rank/world/commits/1.json.gz')),true);
    check($r[1]===[50000,0],'No activity ceiling; known zero retained');
    check(Country::resolve('Rio de Janeiro, Brazil')==='BR','Brazil location');
    check(Country::resolve('Glasgow, Scotland')==='GB','UK location');
    check(Country::resolve('Brazil, Germany')==='ZZ','Conflicting locations');
    check(Country::resolve('unknown')==='ZZ','Unknown location');
    $db->suppress([1]);
    $stmt->execute(['id'=>1,'login'=>'zero-followers','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    check((int)$db->pdo->query('SELECT COUNT(*) FROM actors WHERE id=1')->fetchColumn()===0,'Opt-out survives discovery');
    check((int)$db->pdo->query('SELECT COUNT(*) FROM daily WHERE actor_id=1')->fetchColumn()===0,'Opt-out cascades');

    check($m['profile_encoding']==='ordered-columns-v1' && $m['profile_defaults']['commits']===null && $m['profile_defaults']['events']===0,'Unknown annual metric differs from observed zero');
    $path='rank/world/profiles/1.json';
    $group=AssetVersions::group($path);
    $versions=$m['asset_versions'][$group];
    if(is_string($versions)){
        $catalog=gzdecode(file_get_contents($dir.'/public/versions/'.$group.'.json.gz'));
        check(AssetVersions::digest($catalog)===$versions,'Catalog bytes match manifest version');
        $versions=json_decode($catalog,true);
    }
    $plain=gzdecode(file_get_contents($dir.'/public/'.$path.'.gz'));
    check(AssetVersions::digest($plain)===$versions[basename($path)],'Profile bytes match catalog digest');
    $decoded=json_decode($plain,true);
    $index=array_search('zero-followers',$decoded[1],true);
    check($index!==false && $packedIds[$index]===1,'Columnar profile retains immutable ID');
    check(AssetVersions::group('rank/world/events/128.json')==='rank/world/events/0' && AssetVersions::group('rank/world/events/129.json')==='rank/world/events/1','Bounded version catalogs');
    check(GitHub::tuneActiveBatch(2,2,2,2.0,false)===3,'Fast complete active batch can grow');
    check(GitHub::tuneActiveBatch(8,8,8,2.0,false)===8,'Active batch has an independent safety cap');
    check(GitHub::tuneActiveBatch(6,6,0,10.1,true)===3,'Slow failed active batch shrinks');
    check(GitHub::tuneActiveBatch(1,1,0,9.0,true)===1,'Very expensive active profiles can be queried individually');
    check(GitHub::tuneActiveBatch(4,4,3,1.0,false)===4,'Partial success does not increase active batch size');
    $denseDb=new Database(':memory:');
    $st=$denseDb->actorStatement();
    for($i=1;$i<=1400;$i++){
        $st->execute(['id'=>$i,'login'=>sprintf('dense-%05d',$i),'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    }
    $denseDb->pdo->exec("UPDATE actors SET country='BR' WHERE id%10=0");
    $dm=(new Exporter($denseDb))->write($dir.'/dense');
    $zz=$dm['regions']['ZZ']['metrics']['events'];
    check($zz['count']===1260 && $zz['zero_count']===1260 && $zz['zero_from_profiles']===true,'Dense unknown zero region reuses global chunks');
    check(!is_dir($dir.'/dense/rank/ZZ/zero'),'No redundant unknown zero data');
    $zi=json_decode(gzdecode(file_get_contents($dir.'/dense/rank/ZZ/zero-index.json.gz')),true);
    check($zi['events']===[[1,1260]],'Exact filtered prefix counts');
    $denseDb->pdo->exec("UPDATE actors SET commits=1,contributions=1,all_contributions=1");
    $dm=(new Exporter($denseDb))->write($dir.'/dense-positive');
    $zz=$dm['regions']['ZZ']['metrics']['commits'];
    check($zz['positive_from_world']===true && $zz['count']===1260 && $zz['chunks']===2,'Dense positive ranking reuses global chunks');
    check(!is_dir($dir.'/dense-positive/rank/ZZ/commits'),'No redundant unknown positive data');
    check(json_decode(gzdecode(file_get_contents($dir.'/dense-positive/rank/ZZ/commits-index.json.gz')),true)===[[1,900],[2,1260]],'Exact positive prefix counts');
    $compactDb=new Database(':memory:');
    $compactDb->actorStatement()->execute(['id'=>77,'login'=>'compact','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $compactDb->pdo->exec("INSERT INTO daily VALUES (77,'2000-01-01',100,50,10,5,0)");
    $compactDb->pdo->prepare('INSERT INTO daily VALUES (77,?,10,2,1,0,0)')->execute([gmdate('Y-m-d',time()-86400)]);
    $compactDb->pdo->exec('CREATE TABLE snapshots (id INTEGER)');
    $compactDb->pdo->exec("INSERT INTO snapshots VALUES(77)");
    $compactDb->pdo->exec("INSERT INTO hours VALUES ('2000-01-01T00:00:00Z','fixture',100,10,'old')");
    $compactDb->pdo->exec("CREATE INDEX actors_queue ON actors(next_attempt,metrics_at,seen_at)");
    $result=$compactDb->compact();
    check($result['expired_daily_rows']===1 && $result['expired_hours']===1,'Only expired archive data removed');
    check((int)$compactDb->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===10,'Compaction preserves exact rolling metrics');
    check((int)$compactDb->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('snapshots','actors_queue')")->fetchColumn()===0,'Obsolete snapshots and broad index removed');
    $codecRows=[[1,1,0,0,0,0],[128,1000,456,20,19,1],[999999999999,9000000,100,10,1,1]];
    $encoded=DailyCodec::encode($codecRows);
    check(DailyCodec::decode($encoded,3,1,999999999999)===$codecRows,'Varint delta counter codec is lossless');
    $rejected=false;try{DailyCodec::decode($encoded,2,1,128);}catch(RuntimeException){$rejected=true;}
    check($rejected,'Counter codec refuses inconsistent row counts');
    $wd=new Database(':memory:');
    $wd->actorStatement()->execute(['id'=>1,'login'=>'window','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $wd->pdo->exec("INSERT INTO daily VALUES (1,'2025-12-01',12,5,1,1,2),(1,'2025-12-02',4,1,1,0,1),(1,'2026-12-01',7,1,1,1,1)");
    $wd->syncRolling('2025-12-01','2026-12-01');
    check((int)$wd->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===16,'Completed UTC days exclude current day');
    $wd->syncRolling('2025-12-02','2026-12-02');
    check((int)$wd->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===11,'Expired day subtracted and entering day added exactly');
    $wd->syncRolling('2025-12-01','2026-12-01');
    check((int)$wd->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===16,'Window transition is reversible while daily rows exist');
    $packDb=new Database(':memory:');
    $st=$packDb->actorStatement();
    foreach([1,2,99999] as $id)$st->execute(['id'=>$id,'login'=>'packed-'.$id,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $packDb->pdo->exec("INSERT INTO daily VALUES (1,'2025-12-01',12,5,1,1,2),(2,'2025-12-01',3,1,0,0,0),(1,'2025-12-02',4,1,1,0,1),(99999,'2025-12-02',5,1,0,2,1),(1,'2026-12-01',7,1,1,1,1)");
    $packDb->syncRolling('2025-12-01','2026-12-01');
    check((int)$packDb->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===24,'Exact completed-day window excludes current day');
    $pr=DailyPack::pack($packDb,20,1000,'2026-12-01');
    check($pr['packed_rows']===4 && (int)$packDb->pdo->query('SELECT COUNT(*) FROM daily')->fetchColumn()===1,'Cold day rows stored once as blocks');
    check((int)$packDb->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===24,'Packing does not modify rolling sums');
    $packDb->syncRolling('2025-12-02','2026-12-02');
    check((int)$packDb->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===16,'Subtract expired packed day and add entering day');
    $packDb->pdo->beginTransaction();DailyPack::unpackDay($packDb->pdo,'2025-12-02');$packDb->pdo->commit();
    check((int)$packDb->pdo->query("SELECT SUM(events) FROM daily WHERE day='2025-12-02'")->fetchColumn()===9,'Exact day reconstruction for repair');
    DailyPack::pack($packDb,20,1000,'2026-12-01');
    $packDb->suppress([99999]);
    foreach($packDb->pdo->query('SELECT * FROM daily_packs') as $block){
        foreach(DailyCodec::decode($block['payload'],(int)$block['row_count'],(int)$block['first_actor'],(int)$block['last_actor']) as $row)
            check($row[0]!==99999,'Opt-out removes packed identity');
    }
    check((int)$packDb->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===11,'Opt-out removes rolling totals');
    $packDb->syncRolling('2025-12-03','2026-12-03');
    check((int)$packDb->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===7,'Second expiry preserves current sample exactly');
    // Packed archive deltas, a UTC boundary change, and suppression after planning.
    $pbase=new Database($dir.'/packed-base.sqlite');
    $pbase->setMeta('checkpoint_generation','packed-generation');
    $deltaFile=$dir.'/packed-delta.sqlite';
    $pd=Delta::create($pbase,$deltaFile,[]);
    $st=$pd->actorStatement();
    foreach([2001,2002] as $id)$st->execute(['id'=>$id,'login'=>'delta-'.$id,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $yesterday=gmdate('Y-m-d',time()-86400);
    $today=gmdate('Y-m-d');
    $st=$pd->pdo->prepare('INSERT INTO daily VALUES (?,?,10,2,1,0,0)');
    $st->execute([2001,$yesterday]);$st->execute([2002,$yesterday]);$st->execute([2001,$today]);
    $pd->syncRolling();
    check((int)$pd->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===20,'Delta excludes incomplete day');
    $packedStats=DailyPack::pack($pd,10,1000,gmdate('Y-m-d',time()+86400),true);
    check($packedStats['packed_rows']===3,'Delta packed all fixture rows');
    $pd=null;
    $pbase->suppress([2002]);
    Delta::merge($pbase,$deltaFile);
    check((int)$pbase->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===10,'Packed delta merges exact rolling counts and respects new suppression');
    check((int)$pbase->pdo->query('SELECT SUM(row_count) FROM daily_packs')->fetchColumn()===2,'Suppressed packed rows removed');
    $next=(new DateTimeImmutable($today.'T00:00:00Z'))->modify('+1 day')->format('Y-m-d');
    $pbase->syncRolling(null,$next);
    check((int)$pbase->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===20,'Packed current-day delta enters at midnight');
    // Fallback when the incoming rolling window predates the receiving checkpoint.
    $other=new Database($dir.'/packed-other.sqlite');
    $other->setMeta('checkpoint_generation','packed-generation');
    $st=$other->actorStatement();$st->execute(['id'=>2001,'login'=>'delta-2001','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $other->syncRolling(gmdate('Y-m-d',time()-366*86400),$yesterday);
    // Use a copy with intentionally older rolling metadata to force recomputation.
    $older=new Database($dir.'/packed-older.sqlite');
    $older->setMeta('archive_base_generation','packed-generation');
    $st=$older->actorStatement();$st->execute(['id'=>3001,'login'=>'older','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $older->pdo->prepare('INSERT INTO daily VALUES (3001,?,9,3,1,0,0)')->execute([$yesterday]);
    $older->syncRolling(gmdate('Y-m-d',time()-366*86400),$yesterday);
    DailyPack::pack($older,10,1000,$today,true);
    $older=null;
    Delta::merge($other,$dir.'/packed-older.sqlite');
    check((int)$other->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===9,'Packed delta with different window recomputes the eligible range');
    $indexDb=new Database(':memory:');
    $stmt=$indexDb->actorStatement();
    for($id=1;$id<=1100;$id++)$stmt->execute(['id'=>$id,'login'=>'index-'.$id,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $indexDb->pdo->exec("DROP INDEX actors_pending_active;CREATE INDEX actors_pending_active ON actors(seen_at DESC,id) WHERE metrics_at IS NULL AND failures=0 AND seen_at>'1970-01-01T00:00:00Z';CREATE INDEX actors_pending_id ON actors(id) WHERE metrics_at IS NULL AND failures=0");
    $before=$indexDb->pdo->query("SELECT id FROM actors WHERE metrics_at IS NULL AND failures=0 AND seen_at>'1970-01-01T00:00:00Z' ORDER BY seen_at DESC,id LIMIT 100")->fetchAll();
    $ir=$indexDb->compact();
    $after=$indexDb->pdo->query("SELECT id FROM actors WHERE metrics_at IS NULL AND failures=0 AND seen_at>'1970-01-01T00:00:00Z' ORDER BY seen_at DESC,id LIMIT 100")->fetchAll();
    check($before===$after && $ir['indexes_changed'],'Slim indexes preserve deterministic queue order');
    check(count($indexDb->pdo->query('PRAGMA index_info(actors_pending_active)')->fetchAll())===1,'Implicit rowid provides tie-break');
    check(!(bool)$indexDb->pdo->query("SELECT 1 FROM sqlite_master WHERE name='actors_pending_id'")->fetchColumn(),'Dense pending ID index removed');
    // Keep the samples inside the rolling window: compact() expires older ones.
    $indexDb->pdo->prepare('UPDATE actors SET metrics_at=? WHERE id<=1000')->execute([$date]);
    $indexDb->compact();
    check((bool)$indexDb->pdo->query("SELECT 1 FROM sqlite_master WHERE name='actors_pending_id'")->fetchColumn(),'Sparse pending ID index restored when useful');
    $recPath=$dir.'/recovery.sqlite';
    $recDb=new Database($recPath);
    $rejected=false;
    try{Recovery::stamp($recPath,'archive','123');}catch(RuntimeException){$rejected=true;}
    check($rejected,'Unfinished archive not eligible for recovery');
    $recDb->setMeta('last_collect','{"hours":1}');
    Recovery::stamp($recPath,'archive','123');
    Recovery::verify($recPath,'archive','123');
    $rejected=false;try{Recovery::verify($recPath,'archive','124');}catch(RuntimeException){$rejected=true;}
    check($rejected,'Recovered archive must match exact artifact ID');
    $recDb->setMeta('api_base_generation','generation');
    Recovery::stamp($recPath,'api','123');
    $rejected=false;try{Recovery::verify($recPath,'archive','123');}catch(RuntimeException){$rejected=true;}
    check($rejected,'Different lane cannot use the same recovery seal');
    $generationBase=new Database(':memory:');
    $generationBase->setMeta('checkpoint_generation','archive-generation-a');
    Delta::plan($generationBase,$dir.'/gen-plan.sqlite');
    $genPlan=new Database($dir.'/gen-plan.sqlite');
    $genDelta=Delta::create($genPlan,$dir.'/gen-delta.sqlite',[]);
    check($genDelta->meta('archive_base_generation')==='archive-generation-a','Archive plan propagates exact generation');
    $generationBase->setMeta('checkpoint_generation','archive-generation-b');
    $rejected=false;
    try{Delta::merge($generationBase,$dir.'/gen-delta.sqlite');}catch(RuntimeException){$rejected=true;}
    check($rejected,'Wrong archive generation cannot be merged');
    $generationBase->setMeta('checkpoint_generation','archive-generation-a');
    check(Delta::merge($generationBase,$dir.'/gen-delta.sqlite')['merged_hours']===0,'Matching archive generation accepted');
    $fpDb=new Database(':memory:');
    $fpDb->actorStatement()->execute(['id'=>1,'login'=>'visible','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $at=time();
    $f1=Publication::fingerprint($fpDb,'revision-one',$at);
    $fpDb->setMeta('last_refresh','{"elapsed_seconds":99}');
    $fpDb->setMeta('graphql_retry_at','123');
    $fpDb->pdo->exec('UPDATE actors SET next_attempt=99,failures=3 WHERE id=1');
    check(Publication::fingerprint($fpDb,'revision-one',$at)===$f1,'Queue-only changes do not trigger publication');
    check(Publication::fingerprint($fpDb,'revision-two',$at)!==$f1,'Site code revision invalidates publication');
    $fpDb->pdo->exec("UPDATE actors SET country='BR' WHERE id=1");
    $f2=Publication::fingerprint($fpDb,'revision-one',$at);
    check($f2!==$f1,'Location change invalidates publication');
    $fpDb->pdo->exec('UPDATE actors SET commits=0,contributions=0,all_contributions=0 WHERE id=1');
    $f3=Publication::fingerprint($fpDb,'revision-one',$at);
    check($f3!==$f2,'Known zero is distinct from unknown sample');
    $fpDb->pdo->exec("UPDATE actors SET status='retry' WHERE id=1");
    check(Publication::fingerprint($fpDb,'revision-one',$at)!==$f3,'Visible sample status invalidates publication');
    $f4=Publication::fingerprint($fpDb,'revision-one',$at);
    $fpDb->suppress([1]);
    check(Publication::fingerprint($fpDb,'revision-one',$at)!==$f4,'Opt-out invalidates publication');
    check(Publication::fingerprint($fpDb,'revision-one',$at+86400)!==Publication::fingerprint($fpDb,'revision-one',$at),'UTC rollover invalidates rolling coverage');
    $fast=CycleBudget::api(['attempted'=>1000,'updated'=>1000,'elapsed_seconds'=>20],['attempted'=>1000,'elapsed_seconds'=>100],0,0,$at,true);
    check($fast['profile_seconds']===180 && $fast['profile_limit']===8000 && $fast['annual_limit']===12000 && $fast['total_seconds']===2700,'Fast lanes expand only within the plan and time budget');
    $slow=CycleBudget::api(['attempted'=>100,'updated'=>1,'elapsed_seconds'=>20],[],0,0,$at,true);
    check($slow['profile_seconds']===90 && $slow['profile_limit']===4000,'Slow profile lane yields time to annual sampling');
    $blocked=CycleBudget::api([],[],$at+4000,$at+4000,$at,true);
    check($blocked['profile_seconds']===0 && $blocked['rest_seconds']===0,'Respect persisted API cooldowns');
    // Replay rounded-up elapsed lane times from a full production cycle:
    // 181s profiles, 120s geo, 86s discovery. Reclaim actual remaining time.
    check(CycleBudget::annualRemaining($at+2700,$at+181+120+86,true)===2313,'Unused discovery reservations are returned to annual collection');
    check(CycleBudget::annualRemaining($at+245,$at+20,false)===180,'Smoke annual work remains bounded');
    check(CycleBudget::annualRemaining($at+2700,$at+2701,true)===0,'No API work after the deadline');
    check(CycleBudget::geoTopUpSeconds($at+2700,$at+1888,true)===807,'Reuse idle time in the latest measured production cycle for geography');
    check(CycleBudget::geoTopUpSeconds($at+2700,$at+2690,true)===0,'Do not start a new geography lane near the deadline');
    check(CycleBudget::geoTopUpSeconds($at+2700,$at+1888,false)===0,'Smoke collection remains bounded');

    $large=CycleBudget::archive(['historical_budget'=>144,'mirror_budget'=>24,'hours'=>168,'elapsed_seconds'=>240]);
    check($large['historical']>144 && $large['mirror']>24 && $large['seconds']===1500,'Fast archive grows without more concurrency');
    $small=CycleBudget::archive(['historical_budget'=>144,'mirror_budget'=>24,'hours'=>50,'elapsed_seconds'=>200,'stop_reasons'=>['disk_reserve']]);
    check($small['historical']<144 && $small['mirror']<24,'Disk pressure shrinks archive workload');
    $balanced=CycleBudget::archive(['workers'=>3,'sources'=>['gharchive'=>['hours'=>184,'seconds'=>1478],'opendigger'=>['hours'=>46,'seconds'=>1816]]],['gharchive'=>1192,'opendigger'=>1128],3);
    check($balanced['seconds']===2100 && $balanced['mirror']>96 && $balanced['historical']>0,'Allocate by pending source work and measured cost');
    check($balanced['predicted_worker_seconds']<=$balanced['seconds']*3,'Estimated work fits three workers');
    check(Country::resolve('Belo Horizonte')==='BR' && Country::resolve('Bengaluru')==='IN','Curated city aliases');
    check(Country::resolve('Belo Horizonte, Germany')==='ZZ','Conflicting inferred country remains unknown');
    $upstream=Country::upstream();
    check(count($upstream['countries'])===150 && count($upstream['cross_border_regions'])===2,'Complete pinned upstream geographic preset import');
    $sourceTerms=0;$groups=Country::discoveryTerms();
    foreach($upstream['countries'] as $code=>$preset){
        $sourceTerms+=count($preset['include']);
        $terms=array_map(static fn($t)=>mb_strtolower($t,'UTF-8'),$groups[$code]);
        foreach($preset['include'] as $term)check(in_array(mb_strtolower(trim(str_replace('+',' ',$term)),'UTF-8'),$terms,true),'All imported country terms remain discoverable: '.$code.' '.$term);
    }
    foreach($upstream['cross_border_regions'] as $key=>$preset){
        $sourceTerms+=count($preset['include']);
        foreach($preset['include'] as $term)check(in_array(trim(str_replace('+',' ',$term)),$groups['region:'.$key],true),'All cross-border search terms remain discoverable');
    }
    check($sourceTerms===1720 && count($groups)===252,'No upstream term or region was silently omitted');
    foreach($groups as $terms)check(strlen(GeoDiscovery::query($terms))>10,'Every group has a valid GraphQL search');
    foreach(['Bahia','Fortaleza','Parana','Goiânia','Campinas, SP','Natal, RN','Vitória, ES','Vila Velha, ES','Brasil, BR','São Luís','Manaus','Niterói'] as $loc)
        check(Country::resolve($loc)==='BR','Expanded BR location resolution: '.$loc);
    check(Country::resolve('Kurdistan')==='ZZ' && Country::resolve('Basque Country')==='ZZ','Cross-border regions are not assigned to a single country');
    check(Country::resolve('Paris')==='ZZ' && Country::resolve('Paris, France')==='FR','Homonymous city requires an independent country hint');
    check(Country::resolve('Athens, GA')==='ZZ','Upstream exclusion avoids a false country assignment');
    check(Country::resolve('中国')==='CN' && Country::resolve('東京')==='JP','Short native-script place names retained');
    check(Country::resolve('Amazonas')==='ZZ','Transnational subdivision alone remains ambiguous');
    $smallGroup=GeoDiscovery::groupRange($at,900);
    check($smallGroup['lo']===1167609600 && $smallGroup['hi']===$at-1,'Small candidate populations use one historical interval');
    check(GeoDiscovery::nextGroup($smallGroup,900,$at)['done_until']===$at,'Finished small-population sweep records completion');
    $group=GeoDiscovery::groupRange($at,582000);
    $query=GeoDiscovery::query($groups['BR'],$group);
    check(str_contains($query,'location:"Bahia"')||str_contains($query,'location:"bahia"'),'Grouped query includes upstream state names');
    check(str_contains($query,'created:')&&!str_contains($query,'followers:'),'Grouped date partitions never filter by followers');
    $splitGroup=GeoDiscovery::splitGroup($group,4000);
    check($splitGroup['hi']===$group['hi'] && $splitGroup['lo']>$group['lo'] && $splitGroup['seen']===0,'Oversized search split preserves inclusive upper endpoint');
    $nextGroup=GeoDiscovery::nextGroup($splitGroup,600,$at);
    check($nextGroup['hi']===$splitGroup['lo']-1 && $nextGroup['cursor']===null,'Completed grouped interval advances to the previous exact second');
    $testRange=GeoDiscovery::groupRange($at,582000);
    $nodes=[];
    for($i=1;$i<=100;$i++)$nodes[]=['__typename'=>'User','databaseId'=>$i,'id'=>'geo-node-'.$i,'login'=>'geo-user-'.$i,'location'=>'Bahia','createdAt'=>gmdate('Y-m-d\\TH:i:s\\Z',$testRange['lo'])];
    $data=['userCount'=>150,'nodes'=>$nodes,'pageInfo'=>['hasNextPage'=>true,'endCursor'=>'opaque-next']];
    $page=GeoDiscovery::validatePage($data,$testRange);
    check(count($page['verified'])===100 && $page['seen']===100 && $page['next'] && $page['cursor']==='opaque-next','Direct GraphQL search verifies full first page');
    $testRange['cursor']=$page['cursor'];$testRange['expected']=150;$testRange['seen']=100;$testRange['ids']=array_keys($page['verified']);
    $nodes2=[];
    for($i=101;$i<=150;$i++)$nodes2[]=['__typename'=>'User','databaseId'=>$i,'id'=>'geo-node-'.$i,'login'=>'geo-user-'.$i,'location'=>'Brasil','createdAt'=>gmdate('Y-m-d\\TH:i:s\\Z',$testRange['hi'])];
    $end=['userCount'=>150,'nodes'=>$nodes2,'pageInfo'=>['hasNextPage'=>false,'endCursor'=>'end']];
    $page2=GeoDiscovery::validatePage($end,$testRange);
    check($page2['seen']===150 && !$page2['next'],'Last cursor page completes exact interval');
    foreach(['repeat','count-change','wrong-date','truncated'] as $kind){
        $bad=$end;
        if($kind==='repeat')$bad['nodes'][0]['databaseId']=1;
        if($kind==='count-change')$bad['userCount']=151;
        if($kind==='wrong-date')$bad['nodes'][0]['createdAt']=gmdate('Y-m-d\\TH:i:s\\Z',$testRange['hi']+1);
        if($kind==='truncated')array_pop($bad['nodes']);
        $rejected=false;
        try{GeoDiscovery::validatePage($bad,$testRange);}catch(RuntimeException){$rejected=true;}
        check($rejected,'Incomplete or drifting geographic page must not advance cursor: '.$kind);
    }
    $cursor=0;$schedulerGroups=['BR'=>['Brazil'],'US'=>['USA'],'PT'=>['Portugal'],'IS'=>['Iceland']];
    $schedulerRanges=['BR'=>['cursor'=>'active','seen'=>400,'retry'=>0]];
    $estimates=['BR'=>['candidates'=>582000],'US'=>['candidates'=>1980000]];
    check(GeoDiscovery::selectGroup($schedulerGroups,$schedulerRanges,$estimates,$cursor,1,$at)==='BR','Finish a started page interval before switching populations');
    $fair=[];
    foreach([4,8,12,16] as $turn)$fair[]=GeoDiscovery::selectGroup($schedulerGroups,$schedulerRanges,$estimates,$cursor,$turn,$at);
    check($fair===array_keys($schedulerGroups),'Round-robin reserve services every country even during large-population backfill');
    $denseDb=new Database(':memory:');
    $denseDb->syncRolling();
    $denseDb->pdo->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<12000)
        INSERT INTO actors(id,login,country,seen_at,discovery)
        SELECT i,printf('dense-%05d',i),CASE WHEN i%10=0 THEN 'BR' ELSE 'ZZ' END,'2026-01-01T00:00:00Z','fixture' FROM n");
    $denseDb->pdo->exec("INSERT INTO rolling(actor_id,events,pushes,prs,issues,reviews)
        SELECT id,CASE WHEN id<=4000 THEN 1 WHEN id<=8000 THEN 2 WHEN id<=8100 THEN 3 ELSE 0 END,
        CASE WHEN id<=8000 THEN 1 ELSE 0 END,0,0,0 FROM actors");
    $dense=(new Exporter($denseDb,false))->write($dir.'/dense-ties');
    $wi=$dense['regions']['world']['metrics']['events'];
    $zi=$dense['regions']['ZZ']['metrics']['events'];
    check($wi['materialized_count']===100 && $wi['shared_values']===[[2,4000],[1,4000]] && $wi['zero_count']===3900 && $wi['count']===12000,'Dense tie suffix preserves global positive and zero positions');
    check($zi['materialized_count']===90 && $zi['shared_values']===[[2,3600],[1,3600]] && $zi['count']===10800,'Dense unknown stream shares profiles independently');
    check($dense['regions']['BR']['metrics']['events']['count']===1200 && !isset($dense['regions']['BR']['metrics']['events']['shared_values']),'Sparse country ranking stays self-contained');
    $tie=json_decode(file_get_contents($dir.'/dense-ties/rank/world/events_ties/1.json'),true);
    check(end($tie)[1]===4000 && !file_exists($dir.'/dense-ties/rank/world/events/2.json'),'Tie index replaces duplicated rank chunks');
    $largeIds=array_fill(0,100,['id'=>4294967296,'login'=>'large']);
    foreach($largeIds as &$r)$r+=ProfileCodec::DEFAULTS;
    unset($r);
    check(is_array(ProfileCodec::encode($largeIds)[0]) && ProfileCodec::encode($largeIds)[0][0]===4294967296,'Larger account IDs retain exact array fallback');
    $ranks=[];
    for($i=0;$i<1000;$i++)$ranks[]=['user-'.$i,'ZZ',1,false,null,'pending',10000+$i];
    $ref=RankCodec::encode($ranks,2048);
    check(isset($ref['r']) && $ref['n']===1000,'Consecutive rank identities use shared profile references');
    foreach($ranks as $i=>&$r)$r[6]=$i*2048;
    unset($r);
    $inline=RankCodec::encode($ranks,2048);
    check(isset($inline[0]) && $inline[1]===['runs'=>[1,1000]],'High fan-out remains standalone with run-length counts');
    check(Country::resolve('Georgia')==='ZZ' && Country::resolve('Georgia, USA')==='US' && Country::resolve('Tbilisi, Georgia')==='GE','Ambiguous US state and country disambiguated conservatively');
    $qa=new Database(':memory:');
    $baseTime=strtotime('2026-10-01T00:00:00Z');
    $q=$qa->pdo->prepare("INSERT INTO hours VALUES (?,'fixture',?,123,'sha')");
    for($i=0;$i<10;$i++)$q->execute([gmdate('Y-m-d\\TH:i:s\\Z',$baseTime+$i*86400),$i===9?5:1000]);
    $h1=gmdate('Y-m-d\\TH:i:s\\Z',$baseTime);
    $h2=gmdate('Y-m-d\\TH:i:s\\Z',$baseTime+3600);
    $q->execute([$h2,1000]);
    $q=$qa->pdo->prepare('INSERT INTO archive_samples VALUES (?,?)');
    $a=str_repeat("a",16);$b=str_repeat("b",16);$c=str_repeat("c",16);
    foreach([[$h1,$a.$b],[$h2,$b.$c]] as [$hour,$payload]){
        $q->bindValue(1,$hour);$q->bindValue(2,$payload,\PDO::PARAM_LOB);$q->execute();
    }
    $audit=ArchiveQuality::audit($qa,'2026-10-01T00:00:00Z','2026-11-01T00:00:00Z');
    check($audit['summary']['adjacent_sample_pairs']===1 && $audit['summary']['adjacent_sample_matches']===1,'Detect sampled cross-hour overlap without changing counters');
    check($audit['summary']['volume_anomaly_hours']===1 && $audit['summary']['cross_hour_deduplication']===false,'Flag volume anomaly without claiming complete cross-hour deduplication');
    $qa->pdo->exec("DELETE FROM hours WHERE hour='$h1'");
    check((int)$qa->pdo->query('SELECT COUNT(*) FROM archive_samples')->fetchColumn()===1,'Fingerprint samples expire with hour checkpoints');
    $retryDb=new Database(':memory:');
    $rStart=gmdate('Y-m-d',time()-365*86400).'T00:00:00Z';
    $rEnd=gmdate('Y-m-d',time()-86400).'T23:59:59Z';
    $rNow=gmdate('Y-m-d\\TH:i:s\\Z');
    for($id=601;$id<=606;$id++){
        $retryDb->actorStatement()->execute(['id'=>$id,'login'=>'retry-'.$id,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
        $retryDb->pdo->prepare("UPDATE actors SET failures=1,status='retry' WHERE id=?")->execute([$id]);
        $retryDb->pdo->prepare('INSERT INTO actor_nodes VALUES (?,?,0)')->execute([$id,'node-'.$id]);
        $retryDb->pdo->prepare('INSERT INTO metric_parts VALUES (?,?,?,?,?,?,?)')->execute([$id,$rStart,$rEnd,2,0,null,$rNow]);
    }
    $retryMock=new class implements GitHubApi {
        public int $requests=0;
        public function github(string $path,?array $body=null):array{
            ++$this->requests;
            preg_match('/nodes\(ids:(\[[^]]+\])\)/',$body['query'],$matches);
            if(!$matches)throw new RuntimeException('Expected grouped retry');
            $nodes=[];
            foreach(json_decode($matches[1],true) as $node){
                $id=(int)substr($node,5);
                $nodes[]=['databaseId'=>$id,'id'=>$node,'login'=>'retry-'.$id,'location'=>'Brazil','contributionsCollection'=>['contributionCalendar'=>['totalContributions'=>5]]];
            }
            return ['data'=>['g0'=>$nodes,'rateLimit'=>['remaining'=>100]]];
        }
    };
    $rs=(new GitHub($retryDb,$retryMock))->refresh(6,20);
    check($rs['updated']===6 && $rs['retry_grouped_accounts']===6 && $retryMock->requests===2,'Same-window partial fields are recovered in two grouped requests instead of six singletons');
    $freshDb=new Database(':memory:');
    foreach([[301,6,1,true],[302,10,1,false],[303,31,1,false],[304,89,0,false],[305,91,0,false],[306,8,1,true],[307,0,null,true]] as [$id,$age,$value,$active]){
        $sample=gmdate('Y-m-d\\TH:i:s\\Z',time()-$age*86400);
        $freshDb->actorStatement()->execute(['id'=>$id,'login'=>'age-'.$id,'bot'=>0,'seen'=>$active?$date:'1970-01-01T00:00:00Z','source'=>'fixture']);
        if($value!==null)$freshDb->pdo->prepare('UPDATE actors SET commits=?,contributions=?,all_contributions=?,metrics_at=?,window_end=? WHERE id=?')->execute([$value,$value,$value,$sample,$sample,$id]);
    }
    $agePlan=$freshDb->pdo->query("EXPLAIN QUERY PLAN SELECT id FROM actors WHERE metrics_at IS NOT NULL AND COALESCE(window_end,metrics_at)<'2099-01-01' ORDER BY COALESCE(window_end,metrics_at),id LIMIT 10")->fetchAll();
    check(str_contains(json_encode($agePlan),'actors_sample_age'),'Stale candidates use measured window age index');
    $beforeRefresh=(new Exporter($freshDb,false))->write($dir.'/freshness-public');
    check($beforeRefresh['regions']['world']['freshness']===['known'=>6,'within_7_days'=>1,'due'=>3],'Freshness distinguishes recent, due and not-yet-due official samples');
    check($beforeRefresh['regions']['ZZ']['freshness']===$beforeRefresh['regions']['world']['freshness'],'Unresolved regional freshness agrees with its own population');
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
    $frozen=new Database(':memory:');
    $frozen->actorStatement()->execute(['id'=>301,'login'=>'age-301','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $githubFrozen=new GitHub($frozen,$freshMock);
    $queues=$githubFrozen->annualCandidates(10,time());
    $frozen->actorStatement()->execute(['id'=>302,'login'=>'age-302','bot'=>0,'seen'=>$date,'source'=>'github-users']);
    $githubFrozen->refresh(10,20,$queues);
    check($freshMock->ids===[301],'Work-conserving lane never measures newly enumerated unplanned accounts');
    check($frozen->pdo->query('SELECT metrics_at FROM actors WHERE id=302')->fetchColumn()===null,'New discovery remains pending until next authoritative plan');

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
    // Node IDs are acquired from existing API responses, never synthesized.
    $nodeDb=new Database(':memory:');
    $nodeMock=new class implements GitHubApi {
        public array $queries=[];
        public function github(string $path,?array $body=null):array{
            if(str_starts_with($path,'users?')){
                return [
                    ['id'=>901,'login'=>'old-name','node_id'=>'opaque-node-one','type'=>'User'],
                    ['id'=>902,'login'=>'another','node_id'=>'opaque-node-two','type'=>'User'],
                    ['id'=>903,'login'=>'opted-out','node_id'=>'opaque-node-three','type'=>'User'],
                ];
            }
            $this->queries[]=$body['query'];
            check(str_contains($body['query'],'g0:nodes(ids:["opaque-node-one","opaque-node-two"])')||str_contains($body['query'],'g0:nodes(ids:["opaque-node-two","opaque-node-one"])'),'Known identities grouped by official node ID');
            check(!str_contains($body['query'],'user(login:'),'Do not resolve known node IDs by login again');
            $c=static fn(int $n)=>['totalCommitContributions'=>$n,'restrictedContributionsCount'=>0,'contributionCalendar'=>['totalContributions'=>$n+1]];
            return ['data'=>['rateLimit'=>['remaining'=>100],'g0'=>[
                ['databaseId'=>902,'id'=>'opaque-node-two-new','login'=>'another','location'=>'Brazil','contributionsCollection'=>$c(200)],
                ['databaseId'=>901,'id'=>'opaque-node-one-new','login'=>'renamed','location'=>'Brazil','contributionsCollection'=>$c(100)],
                ['databaseId'=>999,'id'=>'unrelated','login'=>'unrelated','contributionsCollection'=>$c(999)],
            ]]];
        }
    };
    $nodeDb->suppress([903]);
    $nodes=new GitHub($nodeDb,$nodeMock);
    $nodes->discover(1,10);
    check((int)$nodeDb->pdo->query('SELECT COUNT(*) FROM actor_nodes')->fetchColumn()===2,'Suppressed IDs never enter node cache');
    $nr=$nodes->refresh(2,10);
    check($nr['updated']===2 && $nr['node_lookups']===2 && count($nodeMock->queries)===1,'Node batch reuses two identities in one query');
    $r=$nodeDb->pdo->query('SELECT login,commits FROM actors WHERE id=901')->fetch();
    check($r['login']==='renamed' && $r['commits']===100,'Response reassociated by numeric ID and login updated');
    check($nodeDb->pdo->query('SELECT node_id FROM actor_nodes WHERE actor_id=901')->fetchColumn()==='opaque-node-one-new','Provider-issued replacement node ID cached');
    check((int)$nodeDb->pdo->query('SELECT COUNT(*) FROM actors')->fetchColumn()===2,'Unrequested response identity ignored');
    $nodeDb->suppress([901]);
    check((int)$nodeDb->pdo->query('SELECT COUNT(*) FROM actor_nodes')->fetchColumn()===1,'Opt-out cascades to node cache');

    $missingDb=new Database(':memory:');
    $missingDb->actorStatement()->execute(['id'=>904,'login'=>'outdated','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $missingMock=new class implements GitHubApi {
        public int $graphql=0;
        public int $rest=0;
        public function github(string $path,?array $body=null):array{
            if($path==='user/904'){++$this->rest;throw new RuntimeException('GitHub HTTP 404');}
            ++$this->graphql;
            return ['data'=>['u904'=>null,'rateLimit'=>['remaining'=>100]],'errors'=>[['type'=>'NOT_FOUND','path'=>['u904']]]];
        }
    };
    $missingClient=new GitHub($missingDb,$missingMock);
    $missingClient->refresh(1,10);
    $missingDb->pdo->exec('UPDATE actors SET next_attempt=0 WHERE id=904');
    $mr=$missingClient->refresh(1,10);
    check($mr['identity_cooldowns']===1 && $missingMock->graphql===1 && $missingMock->rest===1,'NOT_FOUND triggers immutable REST lookup without redundant GraphQL');
    check((int)$missingDb->pdo->query('SELECT next_attempt FROM actors WHERE id=904')->fetchColumn()>=time()+29*86400,'Confirmed ID 404 cached for 30 days');
    $missingClient->refresh(1,10);
    check($missingMock->rest===1 && $missingMock->graphql===1,'Missing identity cooldown prevents repeated queries');
    $profileDb=new Database(':memory:');
    foreach([911,912,913] as $id)$profileDb->actorStatement()->execute(['id'=>$id,'login'=>'profile-'.$id,'bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $profileMock=new class implements GitHubApi {
        public array $queries=[];
        public function github(string $path,?array $body=null):array{
            $query=$body['query'];$this->queries[]=$query;
            $data=['rateLimit'=>['remaining'=>100]];
            preg_match_all('/u(\\d+):user/',$query,$matches);
            if(str_contains($query,'known:nodes')){
                $data['known']=[['databaseId'=>911,'id'=>'node-911','login'=>'profile-911'],['databaseId'=>912,'id'=>'node-912','login'=>'profile-912']];
            }
            if(str_contains($query,'g0:nodes')){
                check(!preg_match('/login location/',$query),'Known fresh profiles do not request location during annual samples');
                $data['g0']=[];
                foreach([911,912] as $id)$data['g0'][]=['databaseId'=>$id,'id'=>'node-'.$id,'login'=>'profile-'.$id,'contributionsCollection'=>['totalCommitContributions'=>3,'restrictedContributionsCount'=>0,'contributionCalendar'=>['totalContributions'=>4]]];
            }
            foreach($matches[1] as $id){
                $id=(int)$id;
                $u=['databaseId'=>$id,'id'=>'node-'.$id,'login'=>'profile-'.$id,'location'=>$id===911?'Brazil':null];
                if(str_contains($query,'contributionsCollection'))$u['contributionsCollection']=['totalCommitContributions'=>3,'restrictedContributionsCount'=>0,'contributionCalendar'=>['totalContributions'=>4]];
                $data['u'.$id]=$u;
            }
            $errors=[];
            if(!str_contains($query,'contributionsCollection')&&isset($data['u913']))$errors=[['type'=>'RESOURCE_LIMITS_EXCEEDED','path'=>['u913','location']]];
            return ['data'=>$data,'errors'=>$errors];
        }
    };
    $pc=new GitHub($profileDb,$profileMock);
    $pr=$pc->profiles(3,10);
    check($pr['updated']===2 && $pr['requests']===1,'Cheap profile query persists verified null and non-null locations');
    check((int)$profileDb->pdo->query('SELECT COUNT(commits) FROM actors')->fetchColumn()===0,'Identity-only queries never fabricate annual counts');
    check((int)$profileDb->pdo->query('SELECT COUNT(profile_at) FROM actors')->fetchColumn()===2,'Errored location is not marked checked');
    // Check cache reuse and preserve the measured country even though the subsequent response omits location.
    $profileDb->pdo->exec('UPDATE actors SET next_attempt=2147483647 WHERE id=913');
    $pr=$pc->profiles(3,10);
    check($pr['attempted']===0 && count($profileMock->queries)===1,'Completed profile discovery not repeated');
    $rr=$pc->refresh(2,10);
    check($rr['updated']===2,'Annual queries reuse known node IDs and cached profiles');
    check($profileDb->pdo->query('SELECT country FROM actors WHERE id=911')->fetchColumn()==='BR','Omitted location must not overwrite cached country');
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
    // Compact API work must preserve authoritative event aggregates and
    // samples for identities that exist outside its bounded candidate list.
    $apiBase=new Database($dir.'/api-base.sqlite');
    $now=gmdate('Y-m-d\\TH:i:s\\Z');
    $st=$apiBase->actorStatement();
    foreach([1001,1002,1003,1004,1005] as $id){
        $st->execute(['id'=>$id,'login'=>'api-'.$id,'bot'=>0,'seen'=>$now,'source'=>'fixture']);
    }
    $apiBase->pdo->prepare("UPDATE actors SET metrics_at=?,profile_at=?,window_end=?,commits=987,contributions=990,all_contributions=990,country='BR',status='ok' WHERE id IN (1003,1004,1005)")->execute([$now,$now,$now]);
    $apiBase->pdo->prepare('INSERT INTO daily VALUES (1001,?,100,80,4,2,1)')->execute([gmdate('Y-m-d',time()-86400)]);
    $apiBase->pdo->prepare('INSERT INTO daily VALUES (1003,?,30,20,2,1,1)')->execute([gmdate('Y-m-d',time()-86400)]);
    $apiBase->syncRolling();
    $apiBase->pdo->prepare('INSERT INTO metric_parts VALUES (1001,?,?,10,NULL,NULL,?)')->execute([gmdate('Y-m-d',time()-365*86400).'T00:00:00Z',gmdate('Y-m-d',time()-86400).'T23:59:59Z',$now]);
    $apiBase->pdo->exec("INSERT INTO actor_nodes VALUES (1001,'old-node',0),(1003,'already-known',0)");
    $apiBase->setMeta('checkpoint_generation','base-001');
    $apiBase->setMeta('users_since','998');
    $apiBase->setMeta('graphql_heavy_batch_v1','4');
    $apiBase->setMeta('last_collect','archive-meta');
    $apiBase->suppress([1006]);
    $apiPlanPath=$dir.'/api-plan.sqlite';
    $planStats=MetricsDelta::plan($apiBase,$apiPlanPath,2,2);
    $work=new Database($apiPlanPath);
    check($planStats['planned']===2,'Only due candidates included, not fresh measured users');
    check((int)$work->pdo->query('SELECT count(*) FROM daily')->fetchColumn()===0,'No raw daily history transferred to API worker');
    check((int)$work->pdo->query('SELECT count(*) FROM metric_parts')->fetchColumn()===1,'Partial query cache copied');
    check($work->meta('users_since')==='998' && $work->meta('last_collect')==='','Only API-owned metadata copied');
    check((int)$work->pdo->query('SELECT count(*) FROM suppressed')->fetchColumn()===1,'Opt-outs preserved in API plan');
    // Completed sample removes its partial row, renews its node and identity.
    $work->pdo->exec("UPDATE actors SET login='renamed-1001',country='FR',commits=20,contributions=24,all_contributions=24,status='ok' WHERE id=1001");
    $work->pdo->exec("UPDATE actor_nodes SET node_id='renewed' WHERE actor_id=1001");
    $work->pdo->exec('DELETE FROM metric_parts WHERE actor_id=1001');
    // An identity discovered at the end may already exist in the full base.
    $wst=$work->actorStatement();
    foreach([1003,1006,1007,1008] as $id){
        $wst->execute(['id'=>$id,'login'=>'discovered-'.$id,'bot'=>0,'seen'=>'1970-01-01T00:00:00Z','source'=>'github-users']);
    }
    $work->pdo->exec("INSERT INTO actor_nodes VALUES (1003,'official-new-node',0),(1007,'new-user-node',0),(1008,'node-new-1008',0)");
    check($work->meta('graphql_heavy_batch_v1')==='4','Adaptive active-batch state included in compact API plan');
    $work->setMeta('graphql_heavy_batch_v1','5');
    $work->setMeta('users_since','1007');
    $work->setMeta('last_profiles','profile-stats');
    $work->setMeta('last_collect','wrong-archive-meta');
    $deltaApiPath=$dir.'/api-delta.sqlite';
    $stats=MetricsDelta::seal($work,$deltaApiPath);
    check($stats['changed_accounts']===4 && $stats['planned_changes']===1,'Only mutated records leave the API worker');
    $wrongBase=new Database(':memory:');$wrongBase->setMeta('checkpoint_generation','other');
    $rejected=false;
    try{MetricsDelta::merge($wrongBase,$deltaApiPath);}catch(RuntimeException){$rejected=true;}
    check($rejected,'Wrong checkpoint generation cannot accept API delta');
    $apiBase->suppress([1007]);
    $ms=MetricsDelta::merge($apiBase,$deltaApiPath);
    check($ms['changed_accounts']===4,'Valid delta merged');
    check($apiBase->pdo->query('SELECT login FROM actors WHERE id=1001')->fetchColumn()==='renamed-1001','Renamed identity applied');
    check((int)$apiBase->pdo->query('SELECT commits FROM actors WHERE id=1001')->fetchColumn()===20,'New complete sample applied');
    check((int)$apiBase->pdo->query('SELECT count(*) FROM metric_parts')->fetchColumn()===0,'Completed partial cache cleared');
    check($apiBase->pdo->query('SELECT node_id FROM actor_nodes WHERE actor_id=1001')->fetchColumn()==='renewed','Node cache updated');
    check((int)$apiBase->pdo->query('SELECT commits FROM actors WHERE id=1003')->fetchColumn()===987,'Discovery outside plan does not overwrite existing annual sample');
    check($apiBase->pdo->query('SELECT login FROM actors WHERE id=1003')->fetchColumn()==='api-1003','Verified login outside plan retained');
    check($apiBase->pdo->query('SELECT node_id FROM actor_nodes WHERE actor_id=1003')->fetchColumn()==='official-new-node','Existing account can reuse newly returned opaque ID');
    check((int)$apiBase->pdo->query('SELECT SUM(events) FROM daily')->fetchColumn()===130 && (int)$apiBase->pdo->query('SELECT SUM(events) FROM rolling')->fetchColumn()===130,'No loss of archive or rolling aggregates');
    check((int)$apiBase->pdo->query('SELECT count(*) FROM actors WHERE id IN (1006,1007)')->fetchColumn()===0,'Suppression at planning and merge prevents reinsertion');
    check($apiBase->pdo->query('SELECT login FROM actors WHERE id=1008')->fetchColumn()==='discovered-1008','Previously unknown REST identity inserted without a fake sample');
    check($apiBase->meta('graphql_heavy_batch_v1')==='5','Adaptive active-batch state retained after merge');
    check($apiBase->meta('users_since')==='1007' && $apiBase->meta('last_collect')==='archive-meta','API cursor retained and archive metadata untouched');
    $rejected=false;try{MetricsDelta::merge($apiBase,$deltaApiPath);}catch(RuntimeException){$rejected=true;}
    check($rejected,'Same API generation cannot be merged twice');
    check((int)$apiBase->pdo->query('SELECT count(*) FROM pragma_foreign_key_check')->fetchColumn()===0,'Foreign keys intact after API merge');
    $geoBase=new Database($dir.'/geo-base.sqlite');
    $geoBase->setMeta('checkpoint_generation','geo-base');
    $geoBase->actorStatement()->execute(['id'=>41,'login'=>'already-verified','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $geoBase->pdo->exec("UPDATE actors SET country='BR',profile_at='2026-12-01T00:00:00Z',commits=567,metrics_at='2026-12-01T00:00:00Z',contributions=678,all_contributions=789,status='ok' WHERE id=41");
    $geoBase->suppress([43]);
    MetricsDelta::plan($geoBase,$dir.'/geo-plan.sqlite',0,0);
    $geoWork=new Database($dir.'/geo-plan.sqlite');
    GeoDiscovery::createTable($geoWork);
    foreach([41,42,43,44] as $id)$geoWork->actorStatement()->execute(['id'=>$id,'login'=>'geo-'.$id,'bot'=>0,'seen'=>'1970-01-01T00:00:00Z','source'=>'github-location-search']);
    $q=$geoWork->pdo->prepare('INSERT INTO geo_verified VALUES (?,?,?,?,?)');
    $q->execute([41,'newer-geo-41','GB','2026-12-05T00:00:00Z','node41']);
    $q->execute([42,'geo-42','FR','2026-12-05T00:00:00Z','node42']);
    $q->execute([44,'geo-44','PT','2026-12-05T00:00:00Z','node44']);
    $geoWork->setMeta('geo_state','{"cursor":17,"ranges":{}}');
    $geoWork->setMeta('geo_estimates','{"BR":{"candidates":645565,"checked_at":1796679222,"terms":129,"query":"fixture"}}');
    MetricsDelta::seal($geoWork,$dir.'/geo-delta.sqlite');
    $geoBase->suppress([44]);
    MetricsDelta::merge($geoBase,$dir.'/geo-delta.sqlite');
    check($geoBase->pdo->query('SELECT country FROM actors WHERE id=41')->fetchColumn()==='GB','Verified geo data can enrich an account outside plan');
    check((int)$geoBase->pdo->query('SELECT commits FROM actors WHERE id=41')->fetchColumn()===567,'Geographic enrichment preserves annual counts');
    check($geoBase->pdo->query('SELECT country FROM actors WHERE id=42')->fetchColumn()==='FR','New verified geo account inserted');
    check((int)$geoBase->pdo->query('SELECT count(*) FROM actors WHERE id IN (43,44)')->fetchColumn()===0,'Geo discoveries respect suppression at planning and merge');
    check($geoBase->meta('geo_state')==='{"cursor":17,"ranges":{}}','Geographic cursor persists across API checkpoints');
    check(json_decode($geoBase->meta('geo_estimates'),true)['BR']['candidates']===645565,'Search candidate estimates survive API delta merge');
    // A full parent plus sealed logical mutations must reconstruct every
    // table, not just the published counters, with the recorded UTC clock.
    $jBasePath=$dir.'/journal-parent.sqlite';
    $jBase=new Database($jBasePath);
    $jGen=str_repeat('a',32);$jNext=str_repeat('b',32);
    $jBase->setMeta('checkpoint_generation',$jGen);
    $jBase->actorStatement()->execute(['id'=>1,'login'=>'zero-followers','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    $jBase->syncRolling();
    $jArcPath=$dir.'/journal-archive.sqlite';
    $jArc=Delta::create($jBase,$jArcPath,[$hour]);
    (new Archive($jArc,new Http()))->ingest($hour,'fixture',$file);
    $jArc->setMeta('last_collect','{"hours":1}');
    unset($jArc);
    Recovery::stamp($jArcPath,'archive','12345');
    MetricsDelta::plan($jBase,$dir.'/journal-plan.sqlite',1,1);
    $jWork=new Database($dir.'/journal-plan.sqlite');
    $jWork->pdo->exec("UPDATE actors SET country='BR',profile_at='2026-12-05T00:00:00Z' WHERE id=1");
    MetricsDelta::seal($jWork,$dir.'/journal-api.sqlite');
    unset($jWork,$jBase);
    Recovery::stamp($dir.'/journal-api.sqlite','api','12345');
    $target=$dir.'/journal-target.sqlite';$copy=$dir.'/journal-copy.sqlite';
    copy($jBasePath,$target);copy($jBasePath,$copy);
    $clock=time();putenv('ATLAS_REPLAY_NOW='.$clock);putenv('ATLAS_DEFER_VACUUM=1');
    $jTarget=new Database($target);
    MetricsDelta::merge($jTarget,$dir.'/journal-api.sqlite');
    Delta::merge($jTarget,$jArcPath);
    $jTarget->compact();$jTarget->setMeta('checkpoint_generation',$jNext);
    $sig=CheckpointJournal::signature($jTarget);
    unset($jTarget);putenv('ATLAS_REPLAY_NOW');putenv('ATLAS_DEFER_VACUUM');
    $built=CheckpointJournal::build($copy,$target,$jArcPath,$dir.'/journal-api.sqlite',$dir.'/journal-upload',456,12345,100000000,$clock,str_repeat('c',40));
    check($built['verified']===true,'Journal producer verifies exact replay');
    $manifest=json_decode(file_get_contents($dir.'/journal-upload/checkpoint-journal.json'),true,512,JSON_THROW_ON_ERROR);
    check($manifest['signature']===$sig,'Journal contains complete logical signature');
    $restore=$dir.'/journal-restored.sqlite';copy($jBasePath,$restore);
    CheckpointJournal::replay($restore,$dir.'/journal-upload',$manifest);
    $jRestored=new Database($restore);
    check(CheckpointJournal::signature($jRestored)===$sig && $jRestored->meta('checkpoint_generation')===$jNext,'Verified journal restores actors, daily, archive and API state exactly');
    unset($jRestored);
    $rejected=false;try{CheckpointJournal::replay($restore,$dir.'/journal-upload',$manifest);}catch(RuntimeException){$rejected=true;}
    check($rejected,'Cannot replay journal against wrong generation');
    $broken=$manifest;$broken['files']['archive']['sha256']=str_repeat('0',64);
    $rejected=false;try{CheckpointJournal::replay($restore,$dir.'/journal-upload',$broken);}catch(RuntimeException){$rejected=true;}
    check($rejected,'Corrupted journal component rejected');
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
