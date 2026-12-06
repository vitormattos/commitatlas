<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

/** One-time, review-only repair of the old "submitted" action classifier. */
final class ReviewRepair
{
    public static function pending(Database $base,int $limit):array
    {
        $floor=gmdate('Y-m-d',time()-365*86400).'T00:00:00Z';
        $s=$base->pdo->prepare("SELECT h.*,s.hour IS NULL AS legacy,r.original_sha256,r.original_bytes,r.mirror_sha256,r.mirror_bytes
            FROM hours h LEFT JOIN archive_stats s ON s.hour=h.hour
            LEFT JOIN archive_reconciliations r ON r.hour=h.hour
            WHERE h.hour>=? AND NOT EXISTS(SELECT 1 FROM review_hours v WHERE v.hour=h.hour)
            AND NOT(h.source='gharchive' AND h.hour>=? AND s.hour IS NULL)
            AND (h.source IN ('gharchive','opendigger') OR (h.source='gharchive+opendigger' AND r.hour IS NOT NULL))
            ORDER BY h.hour DESC");
        $s->execute([$floor,Archive::OPENDIGGER_START]);
        $rows=$s->fetchAll();
        if(!$rows||$limit<1)return [];
        // Rotate candidate hours to avoid a permanently unavailable source blocking all others.
        $offset=intdiv(time(),3600)%count($rows);
        return array_slice(array_merge(array_slice($rows,$offset),array_slice($rows,0,$offset)),0,$limit);
    }

    public static function prepare(Database $base,string $dir,int $limit=2):array
    {
        if(file_exists($dir)||!mkdir($dir,0700,true))throw new RuntimeException('Review repair directory must not exist');
        $archive=new Archive($base,new Http());
        $done=0;$failed=0;
        foreach(self::pending($base,$limit) as $h){
            $files=[];
            try{
                $sources=$h['source']==='gharchive+opendigger'
                    ?[['gharchive',$h['original_sha256'],$h['original_bytes']],['opendigger',$h['mirror_sha256'],$h['mirror_bytes']]]
                    :[[$h['source'],$h['sha256'],$h['bytes']]];
                foreach($sources as [$source,$sha,$bytes]){
                    $file=tempnam(sys_get_temp_dir(),'atlas-review-');
                    if($file===false)throw new RuntimeException('Temporary file unavailable');
                    $files[]=$file;
                    $manifest=$archive->fetch($h['hour'],$source,$file);
                    if(!hash_equals($sha,hash_file('sha256',$file))||filesize($file)!==(int)$bytes)
                        throw new RuntimeException('Review repair source differs from checkpoint');
                    if($manifest!==null && (!hash_equals($manifest['sha256'],$sha)||$manifest['compressed_bytes']!==(int)$bytes))
                        throw new RuntimeException('Review repair source differs from manifest');
                }
                $package=self::scan($h,$files);
                $path=$dir.'/'.str_replace(':','-',$h['hour']).'.json';
                file_put_contents($path,json_encode($package,JSON_THROW_ON_ERROR));
                ++$done;
            }catch(\Throwable $e){
                ++$failed;
                fwrite(STDERR,"Review repair ".$h['hour'].": ".$e->getMessage()."\n");
            }finally{foreach($files as $f)if(is_file($f))unlink($f);}
        }
        return ['prepared'=>$done,'failed'=>$failed];
    }

    public static function scan(array $h,array $files):array
    {
        // Only the newly recognized action is needed. Existing submitted counts
        // and all other metrics are left untouched.
        $seen=[];$counts=[];
        foreach($files as $file){
            $stream=gzopen($file,'rb');
            if($stream===false)throw new RuntimeException('Cannot read verified archive');
            try{
                while(($line=gzgets($stream))!==false){
                    if(!str_contains($line,'PullRequestReviewEvent'))continue;
                    $e=json_decode($line,true,512,JSON_THROW_ON_ERROR);
                    if(($e['type']??null)!=='PullRequestReviewEvent'||($e['payload']['action']??null)!=='created')continue;
                    $id=(int)($e['actor']['id']??0);$login=$e['actor']['login']??'';$date=$e['created_at']??'';
                    if($id<=0||!is_string($login)||!preg_match('/^[A-Za-z0-9_-]+(?:\[bot\])?$/D',$login)
                        ||!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}T/',$date))continue;
                    $eid=$e['id']??null;
                    $hash=hash('xxh128',!$h['legacy']&&is_scalar($eid)?implode('|',[$eid,$id,$e['type'],$date,'created']):$line,true);
                    if(isset($seen[$hash]))continue;
                    $seen[$hash]=true;
                    $day=substr($date,0,10);
                    $key=$id.':'.$day;
                    if(!isset($counts[$key]))$counts[$key]=[$id,$day,0];
                    ++$counts[$key][2];
                }
            }finally{gzclose($stream);}
        }
        return ['hour'=>$h['hour'],'source'=>$h['source'],'sha256'=>$h['sha256'],'rows'=>array_values($counts)];
    }

    public static function apply(Database $base,array $package):int
    {
        $base->syncRolling();$pdo=$base->pdo;
        $pdo->beginTransaction();
        try{
            $s=$pdo->prepare('SELECT source,sha256 FROM hours WHERE hour=? AND NOT EXISTS(SELECT 1 FROM review_hours r WHERE r.hour=hours.hour)');
            $s->execute([$package['hour']]);$h=$s->fetch();
            if(!$h||$h['source']!==$package['source']||!hash_equals($h['sha256'],$package['sha256'])){
                $pdo->rollBack();
                return 0; // Already repaired or replaced by source reconciliation.
            }
            $dates=array_unique(array_column($package['rows'],1));
            foreach($dates as $day)if(is_string($day))DailyPack::unpackDay($pdo,$day);
            $daily=$pdo->prepare('UPDATE daily SET reviews=reviews+? WHERE actor_id=? AND day=? AND events>=reviews+?');
            $rolling=$pdo->prepare('UPDATE rolling SET reviews=reviews+? WHERE actor_id=? AND events>=reviews+?');
            $suppressed=$pdo->prepare('SELECT 1 FROM suppressed WHERE id=?');
            $floor=$base->meta('rolling_start');$total=0;
            foreach($package['rows'] as [$id,$day,$n]){
                if(!is_int($id)||$id<=0||!is_string($day)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day)||!is_int($n)||$n<=0)
                    throw new RuntimeException('Invalid review repair row');
                if($day<$floor)continue;
                $suppressed->execute([$id]);if($suppressed->fetchColumn())continue;
                $daily->execute([$n,$id,$day,$n]);
                if($daily->rowCount()!==1)throw new RuntimeException('Review repair does not match existing daily events');
                if($day<$base->meta('rolling_end')){
                    $rolling->execute([$n,$id,$n]);
                    if($rolling->rowCount()!==1)throw new RuntimeException('Review repair does not match rolling events');
                }
                $total+=$n;
            }
            $pdo->prepare('INSERT INTO review_hours VALUES (?)')->execute([$package['hour']]);
            $pdo->commit();
            return $total;
        }catch(\Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }
    }
}
