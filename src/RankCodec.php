<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

/** Bounded dictionary references. Store a standalone rank chunk whenever
 * resolving the shared profiles would cause excessive network fan-out.
 */
final class RankCodec
{
    public const MAX_PROFILE_BLOCKS=3;
    public const MIN_ROWS=100;

    private static function put(int $n):string
    {
        $s='';
        while($n>=128){$s.=chr(($n&127)|128);$n>>=7;}
        return $s.chr($n);
    }

    public static function reference(array $ordinals,int $blockSize):?array
    {
        if(count($ordinals)<self::MIN_ROWS)return null;
        $blocks=[];$previous=0;$raw='';
        foreach($ordinals as $ordinal){
            $ordinal=(int)$ordinal;
            if($ordinal<0)throw new RuntimeException('Negative profile ordinal');
            $blocks[intdiv($ordinal,$blockSize)]=true;
            if(count($blocks)>self::MAX_PROFILE_BLOCKS)return null;
            $delta=$ordinal-$previous;
            $raw.=self::put($delta<0?(-$delta*2-1):$delta*2);
            $previous=$ordinal;
        }
        return ['r'=>base64_encode($raw),'n'=>count($ordinals)];
    }

    public static function runs(array $values):array
    {
        if(!$values)return $values;
        $runs=[];$previous=$values[0];$count=0;
        foreach($values as $v){
            if($v!==$previous){$runs[]=$previous;$runs[]=$count;$previous=$v;$count=0;}
            ++$count;
        }
        $runs[]=$previous;$runs[]=$count;
        return count($runs)*2<count($values)?['runs'=>$runs]:$values;
    }

    public static function encode(array $rows,int $blockSize):array
    {
        $ref=self::reference(array_column($rows,6),$blockSize);
        // Near-consecutive ordinal sequences encode in roughly one byte
        // per row. Avoid constructing/compressing an unused inline vector.
        if($ref!==null&&strlen($ref['r'])<=3*count($rows))return $ref;
        $fields=array_map(static fn($r)=>['country'=>$r[1],'bot'=>(int)$r[3],'metrics_at'=>$r[4],'status'=>$r[5]],$rows);
        $inline=[array_column($rows,0),self::runs(array_column($rows,2)),ProfileCodec::columns($fields,['country'=>'ZZ','bot'=>0,'metrics_at'=>null,'status'=>'pending'])];
        if($ref===null)return $inline;
        // Compare inexpensive compression estimates only for viable reference
        // chunks. Use a margin to justify the extra profile block reads.
        $a=gzencode(json_encode($inline,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),1);
        $b=gzencode(json_encode($ref,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),1);
        return strlen($b)*2<strlen($a)?$ref:$inline;
    }
}
