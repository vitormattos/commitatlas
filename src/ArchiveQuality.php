<?php
declare(strict_types=1);
namespace CommitAtlas;

use PDO;
use RuntimeException;

/** Bounded deterministic cross-hour overlap audit and source-relative volume
 * anomaly detection. Samples are never used to discard valid events.
 */
final class ArchiveQuality
{
    public const SAMPLE_DENOMINATOR=1024;
    public const FINGERPRINT_BYTES=16;

    public static function sample(PDO $pdo):string
    {
        // Use the existing sorted BLOB primary key; no full table scan.
        $stmt=$pdo->query("SELECT fingerprint FROM stage WHERE fingerprint<X'0040' AND NOT EXISTS(SELECT 1 FROM suppressed s WHERE s.id=stage.id) ORDER BY fingerprint");
        $raw='';
        while(($fp=$stmt->fetchColumn())!==false)$raw.=$fp;
        return $raw;
    }

    public static function intersection(string $a,string $b):int
    {
        $width=self::FINGERPRINT_BYTES;$an=strlen($a);$bn=strlen($b);
        if($an%$width||$bn%$width)throw new RuntimeException('Malformed archive fingerprint sample');
        $i=0;$j=0;$count=0;
        while($i<$an&&$j<$bn){
            $cmp=strcmp(substr($a,$i,$width),substr($b,$j,$width));
            if($cmp===0){++$count;$i+=$width;$j+=$width;}
            elseif($cmp<0)$i+=$width;
            else $j+=$width;
        }
        return $count;
    }

    private static function median(array $values):float
    {
        sort($values,SORT_NUMERIC);$n=count($values);
        return $n%2?(float)$values[intdiv($n,2)]:($values[$n/2-1]+$values[$n/2])/2;
    }

    public static function audit(Database $db,string $floor,string $end):array
    {
        $pdo=$db->pdo;
        $stmt=$pdo->prepare('SELECT h.hour,h.source,h.events,s.payload FROM hours h LEFT JOIN archive_samples s ON s.hour=h.hour WHERE h.hour>=? AND h.hour<? ORDER BY h.hour');
        $stmt->execute([$floor,$end]);
        $previousHour=null;$previousSample=null;$pairs=0;$matches=0;$sampled=0;$sampleCount=0;
        $hours=[];$groups=[];$byHour=[];$details=[];
        while($row=$stmt->fetch()){
            $hour=$row['hour'];$source=$row['source'];$stamp=strtotime($hour);
            if($stamp===false)throw new RuntimeException('Invalid archived hour');
            $key=$source.':'.gmdate('N-G',$stamp);
            $dayKey=$source.':'.gmdate('G',$stamp);
            $groups[$key][]=(int)$row['events'];$byHour[$dayKey][]=(int)$row['events'];
            $hours[]=[$hour,$key,$dayKey,(int)$row['events']];
            $payload=$row['payload'];
            if($payload!==null){
                ++$sampled;$n=intdiv(strlen($payload),self::FINGERPRINT_BYTES);$sampleCount+=$n;
                $details[$hour]['sample_count']=$n;
                if($previousHour!==null&&$stamp-$previousHour===3600&&$previousSample!==null){
                    ++$pairs;$overlap=self::intersection($previousSample,$payload);$matches+=$overlap;
                    $details[$hour]['adjacent_sample_matches']=$overlap;
                }
            }
            $previousHour=$stamp;$previousSample=$payload;
        }
        $stmt->closeCursor();
        $medians=[];$anomalies=0;
        foreach($hours as [$hour,$key,$dayKey,$events]){
            $group=count($groups[$key])>=8?$key:$dayKey;
            $values=$groups[$group]??$byHour[$group]??[];
            if(count($values)<8)continue;
            $median=$medians[$group]??=self::median($values);
            if($median<=0)continue;
            if($events<$median/4||$events>$median*4){
                ++$anomalies;
                $details[$hour]['volume_anomaly']=$events<$median/4?'low':'high';
                $details[$hour]['reference_median']=round($median);
            }
        }
        return ['summary'=>['fingerprint_sample_denominator'=>self::SAMPLE_DENOMINATOR,
            'sampled_hours'=>$sampled,'sampled_fingerprints'=>$sampleCount,'adjacent_sample_pairs'=>$pairs,
            'adjacent_sample_matches'=>$matches,'volume_anomaly_hours'=>$anomalies,
            'volume_anomaly_method'=>'source-hour-of-week median, source-hour fallback; <25% or >400%; minimum 8 hours',
            'cross_hour_deduplication'=>false],
            'details'=>$details];
    }
}
