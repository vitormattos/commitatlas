<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use CommitAtlas\{Archive,Country,Database,Exporter,Http};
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
    $r=json_decode(file_get_contents($dir.'/public/rank/world/commits/1.json'),true);
    check($r[0][2]===50000 && $r[1][2]===0,'No activity ceiling; known zero retained');
    check(Country::resolve('Rio de Janeiro, Brazil')==='BR','Brazil location');
    check(Country::resolve('Glasgow, Scotland')==='GB','UK location');
    check(Country::resolve('Brazil, Germany')==='ZZ','Conflicting locations');
    check(Country::resolve('unknown')==='ZZ','Unknown location');
    $db->suppress([1]);
    $stmt->execute(['id'=>1,'login'=>'zero-followers','bot'=>0,'seen'=>$date,'source'=>'fixture']);
    check((int)$db->pdo->query('SELECT COUNT(*) FROM actors WHERE id=1')->fetchColumn()===0,'Opt-out survives discovery');
    check((int)$db->pdo->query('SELECT COUNT(*) FROM daily WHERE actor_id=1')->fetchColumn()===0,'Opt-out cascades');
    echo "All collector, coverage, ranking, pagination and privacy tests passed.\n";
} finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $p){$p->isDir()?rmdir($p->getPathname()):unlink($p->getPathname());}rmdir($dir);
}
