<?php
declare(strict_types=1);

namespace CommitAtlas;

/** Lossless, sparse columnar encoding of the fields used by profile lookup. */
final class ProfileCodec
{
    public const DEFAULTS=[
        'country'=>'ZZ','metrics_at'=>null,'window_start'=>null,'window_end'=>null,
        'commits'=>null,'contributions'=>null,'all_contributions'=>null,
        'events'=>0,'pushes'=>0,'prs'=>0,'issues'=>0,'reviews'=>0,'bot'=>0,'status'=>'pending',
    ];

    public static function encode(array $rows):array
    {
        $ids=array_column($rows,'id');
        // The normal GitHub numeric ID domain fits unsigned 32-bit integers.
        // Keep the original exact array for small blocks or future larger IDs.
        if(count($ids)>=100 && min($ids)>0 && max($ids)<=4294967295)
            $ids=['u32'=>base64_encode(pack('V*',...$ids)),'n'=>count($ids)];
        return [$ids,array_column($rows,'login'),self::columns($rows,self::DEFAULTS)];
    }

    public static function columns(array $rows,array $defaults):array|\stdClass
    {
        $count=count($rows);
        $columns=[];
        foreach($defaults as $name=>$default){
            $values=array_column($rows,$name);
            $changed=0;$sparse=[];$prev=-1;
            foreach($values as $i=>$value){
                if($value===$default)continue;
                ++$changed;
                $sparse[]=$i-$prev;$sparse[]=$value;
                $prev=$i;
            }
            if($changed===0)continue;
            // Use dense vectors for common values and delta-indexed sparse
            // vectors for rare values. Absence is explicitly defined, not zero
            // for unknown GitHub metrics.
            $columns[$name]=$changed*5<=$count?['s'=>$sparse]:$values;
        }
        return $columns?:new \stdClass();
    }
}
