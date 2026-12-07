<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

final class Reconcile
{
    private const COUNTS=['events','pushes','prs','issues','reviews'];

    public static function next(Database $db): ?array
    {
        $q=$db->pdo->prepare("SELECT h.* FROM hours h LEFT JOIN archive_stats s ON s.hour=h.hour
            WHERE h.source='gharchive' AND h.hour>=? AND s.hour IS NULL ORDER BY h.hour");
        $q->execute([Archive::OPENDIGGER_START]);
        $rows=$q->fetchAll();
        return $rows ? $rows[intdiv(time(),3600)%count($rows)] : null;
    }

    public static function prepare(Database $base,string $dir): array
    {
        $hour=self::next($base);
        if($hour===null)return ['ready'=>false,'reason'=>'No legacy hours requiring repair'];
        if(file_exists($dir)||!mkdir($dir,0700,true))throw new RuntimeException('Repair directory must not exist');
        $original=$dir.'/original.gz';$mirror=$dir.'/mirror.gz';
        $collector=new Archive($base,new Http());
        try{
            $collector->fetch($hour['hour'],'gharchive',$original);
            // Do not subtract anything if the original bytes have changed.
            if(!hash_equals($hour['sha256'],hash_file('sha256',$original))||filesize($original)!==(int)$hour['bytes']){
                throw new RuntimeException('Original archive changed; refusing automatic subtraction');
            }
            $manifest=$collector->fetch($hour['hour'],'opendigger',$mirror);
            $summary=self::prepareFiles($base,$hour,$dir,$original,$mirror,$manifest);
            return ['ready'=>true]+$summary;
        }finally{
            foreach([$original,$mirror,$dir.'/union.gz'] as $file)if(is_file($file))unlink($file);
        }
    }

    public static function prepareFiles(Database $base,array $hour,string $dir,string $original,string $mirror,array $manifest): array
    {
        if(!hash_equals($hour['sha256'],hash_file('sha256',$original))||filesize($original)!==(int)$hour['bytes'])
            throw new RuntimeException('Original checksum mismatch');
        if(!hash_equals($manifest['sha256'],hash_file('sha256',$mirror))||filesize($mirror)!==(int)$manifest['compressed_bytes'])
            throw new RuntimeException('Mirror checksum mismatch');
        $old=Delta::create($base,$dir.'/legacy.sqlite',[]);
        $collector=new Archive($old,new Http());
        if($collector->ingest($hour['hour'],'gharchive',$original,null,true)!==(int)$hour['events'])
            throw new RuntimeException('Cannot reproduce original event total');
        $oldLines=(int)$old->pdo->query('SELECT raw_lines FROM archive_stats')->fetchColumn();
        unset($collector,$old);

        // Gzip supports concatenated members. Reuse the verified compressed
        // streams without decoding/re-encoding gigabytes of JSON.
        $union=$dir.'/union.gz';
        $out=fopen($union,'wb');
        if($out===false)throw new RuntimeException('Cannot create union archive');
        try{
            $lastLine='';
            $originalStream=gzopen($original,'rb');
            if($originalStream===false)throw new RuntimeException('Cannot inspect original archive');
            try{while(($line=gzgets($originalStream))!==false)$lastLine=$line;}
            finally{gzclose($originalStream);}
            foreach([$original,$mirror] as $file){
                if($file===$mirror && $lastLine!=='' && !str_ends_with($lastLine,"\n")){
                    // A separate gzip member inserts only the missing record delimiter.
                    $separator=gzencode("\n",1);
                    if($separator===false||fwrite($out,$separator)!==strlen($separator))
                        throw new RuntimeException('Cannot insert record delimiter');
                }
                $in=fopen($file,'rb');
                if($in===false)throw new RuntimeException('Cannot open source archive');
                try{
                    if(stream_copy_to_stream($in,$out)!==filesize($file))throw new RuntimeException('Union write failed');
                }finally{fclose($in);}
            }
        }finally{fclose($out);}
        $new=Delta::create($base,$dir.'/replacement.sqlite',[]);
        $unionManifest=['sha256'=>hash_file('sha256',$union),'compressed_bytes'=>filesize($union),'event_count'=>$oldLines+(int)$manifest['event_count']];
        $n=(new Archive($new,new Http()))->ingest($hour['hour'],'gharchive+opendigger',$union,$unionManifest);
        unset($new);
        $meta=[
            'hour'=>$hour['hour'],'original_sha256'=>$hour['sha256'],
            'original_events'=>(int)$hour['events'],'original_bytes'=>(int)$hour['bytes'],
            'mirror_sha256'=>$manifest['sha256'],'mirror_events'=>(int)$manifest['event_count'],
            'mirror_bytes'=>(int)$manifest['compressed_bytes'],'union_events'=>$n,
        ];
        file_put_contents($dir.'/metadata.json',json_encode($meta,JSON_THROW_ON_ERROR));
        return $meta;
    }

    public static function apply(Database $base,string $dir): array
    {
        $meta=json_decode(file_get_contents($dir.'/metadata.json'),true,512,JSON_THROW_ON_ERROR);
        foreach(['legacy.sqlite','replacement.sqlite'] as $file)if(!is_file($dir.'/'.$file))throw new RuntimeException('Incomplete repair package');
        $base->syncRolling();
        $pdo=$base->pdo;
        $pdo->exec('ATTACH DATABASE '.$pdo->quote(realpath($dir.'/legacy.sqlite')).' AS legacy');
        try{
            $pdo->exec('ATTACH DATABASE '.$pdo->quote(realpath($dir.'/replacement.sqlite')).' AS replacement');
            try{
                foreach(['legacy','replacement'] as $schema){
                    if($pdo->query("PRAGMA $schema.quick_check")->fetchColumn()!=='ok')throw new RuntimeException('Repair database invalid');
                    if((int)$pdo->query("SELECT count(*) FROM $schema.hours")->fetchColumn()!==1)throw new RuntimeException('Repair must contain exactly one hour');
                }
                $pdo->beginTransaction();
                try{
                    $hour=$meta['hour'];
                    $q=$pdo->prepare("SELECT count(*) FROM main.hours h JOIN legacy.hours l ON l.hour=h.hour
                       WHERE h.hour=? AND h.source='gharchive' AND l.source=h.source
                       AND h.sha256=l.sha256 AND h.bytes=l.bytes AND h.events=l.events
                       AND h.sha256=? AND h.events=? AND h.bytes=?
                       AND NOT EXISTS (SELECT 1 FROM main.archive_stats s WHERE s.hour=h.hour)");
                    $q->execute([$hour,$meta['original_sha256'],$meta['original_events'],$meta['original_bytes']]);
                    if((int)$q->fetchColumn()!==1)throw new RuntimeException('Checkpoint no longer matches original legacy hour');
                    $q->closeCursor();
                    $q=$pdo->prepare("SELECT count(*) FROM replacement.hours WHERE hour=? AND source='gharchive+opendigger' AND events=?");
                    $q->execute([$hour,$meta['union_events']]);
                    if((int)$q->fetchColumn()!==1)throw new RuntimeException('Replacement hour mismatch');
                    $q->closeCursor();
                    // Refuse automatic replacement if normalization loses any previously
                    // observed per-account/day metric (including original-only events).
                    $loss=implode(' OR ',array_map(static fn($c)=>"r.$c<l.$c",self::COUNTS));
                    $lost=$pdo->query("SELECT count(*) FROM legacy.daily l LEFT JOIN replacement.daily r
                        ON r.actor_id=l.actor_id AND r.day=l.day
                        WHERE r.actor_id IS NULL OR $loss")->fetchColumn();
                    if((int)$lost!==0)throw new RuntimeException('Union would lose previously observed daily metrics');
                    $floor=$pdo->quote($base->meta('rolling_start'));
                    $ceiling=$pdo->quote($base->meta('rolling_end'));
                    $dates=$pdo->query("SELECT day FROM legacy.daily UNION SELECT day FROM replacement.daily")->fetchAll(\PDO::FETCH_COLUMN);
                    foreach($dates as $day)DailyPack::unpackDay($pdo,$day);
                    $pdo->exec("CREATE TEMP TABLE repair_diff(actor_id INTEGER PRIMARY KEY,events INTEGER,pushes INTEGER,prs INTEGER,issues INTEGER,reviews INTEGER)");
                    $pdo->exec("INSERT INTO repair_diff SELECT actor_id,-SUM(events),-SUM(pushes),-SUM(prs),-SUM(issues),-SUM(reviews) FROM legacy.daily WHERE day >= $floor AND day < $ceiling GROUP BY actor_id");
                    $pdo->exec("INSERT INTO repair_diff SELECT actor_id,SUM(events),SUM(pushes),SUM(prs),SUM(issues),SUM(reviews) FROM replacement.daily WHERE day >= $floor AND day < $ceiling GROUP BY actor_id ON CONFLICT(actor_id) DO UPDATE SET events=events+excluded.events,pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews");
                    $negative=implode(' OR ',array_map(static fn($c)=>"m.$c<l.$c",self::COUNTS));
                    $n=$pdo->query("SELECT count(*) FROM legacy.daily l JOIN main.actors a ON a.id=l.actor_id
                        LEFT JOIN main.daily m ON m.actor_id=l.actor_id AND m.day=l.day
                        WHERE l.day >= $floor AND (m.actor_id IS NULL OR $negative)")->fetchColumn();
                    if((int)$n!==0)throw new RuntimeException('Original daily counts cannot be subtracted safely');
                    $subtract=implode(',',array_map(static fn($c)=>"$c=main.daily.$c-l.$c",self::COUNTS));
                    $pdo->exec("UPDATE main.daily SET $subtract FROM legacy.daily l WHERE main.daily.actor_id=l.actor_id AND main.daily.day=l.day AND l.day >= $floor");
                    $pdo->exec('DELETE FROM main.daily WHERE events=0 AND (actor_id,day) IN (SELECT actor_id,day FROM legacy.daily)');
                    // Preserve verified identities and all existing contribution samples.
                    $pdo->exec(<<<'SQL'
INSERT INTO main.actors(id,login,bot,seen_at,discovery)
SELECT a.id,a.login,a.bot,a.seen_at,a.discovery FROM replacement.actors a
WHERE NOT EXISTS (SELECT 1 FROM main.suppressed s WHERE s.id=a.id)
ON CONFLICT(id) DO UPDATE SET
login=CASE WHEN actors.profile_at IS NULL AND excluded.seen_at>=actors.seen_at THEN excluded.login ELSE actors.login END,
seen_at=MAX(actors.seen_at,excluded.seen_at),bot=MAX(actors.bot,excluded.bot)
SQL);
                    $daily=$pdo->prepare(<<<'SQL'
INSERT INTO main.daily(actor_id,day,events,pushes,prs,issues,reviews)
SELECT d.actor_id,d.day,d.events,d.pushes,d.prs,d.issues,d.reviews
FROM replacement.daily d JOIN main.actors a ON a.id=d.actor_id WHERE d.day>=?
ON CONFLICT(actor_id,day) DO UPDATE SET events=events+excluded.events,
pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews
SQL);
                    $daily->execute([$base->meta('rolling_start')]);unset($daily);
                    // Apply the difference, preserving rolling totals from other packed days.
                    $pdo->exec("INSERT INTO main.rolling(actor_id,events,pushes,prs,issues,reviews) SELECT d.* FROM repair_diff d JOIN main.actors a ON a.id=d.actor_id WHERE 1=1 ON CONFLICT(actor_id) DO UPDATE SET events=events+excluded.events,pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews");
                    $pdo->exec("DELETE FROM main.rolling WHERE events=0");
                    $pdo->exec('DROP TABLE repair_diff');
                    // The old fingerprint sample describes the superseded source.
                    $pdo->exec("DELETE FROM main.archive_samples WHERE hour IN (SELECT hour FROM replacement.hours)");
                    $pdo->exec("UPDATE main.hours SET source=r.source,events=r.events,bytes=r.bytes,sha256=r.sha256 FROM replacement.hours r WHERE main.hours.hour=r.hour");
                    $pdo->exec('INSERT INTO main.archive_stats SELECT * FROM replacement.archive_stats');
                    $pdo->exec('INSERT OR IGNORE INTO main.review_hours SELECT * FROM replacement.review_hours');
                    $q=$pdo->prepare('INSERT INTO main.archive_reconciliations VALUES (?,?,?,?,?,?,?,?)');
                    $q->execute([$hour,$meta['original_sha256'],$meta['original_events'],$meta['original_bytes'],$meta['mirror_sha256'],$meta['mirror_events'],$meta['mirror_bytes'],gmdate('Y-m-d\TH:i:s\Z')]);
                    unset($q);
                    $pdo->commit();
                    return ['reconciled'=>true,'hour'=>$hour,'original_events'=>$meta['original_events'],'union_events'=>$meta['union_events']];
                }catch(\Throwable $e){
                    if($pdo->inTransaction())$pdo->rollBack();
                    throw $e;
                }
            }finally{$pdo->exec('DETACH DATABASE replacement');}
        }finally{$pdo->exec('DETACH DATABASE legacy');}
    }
}
