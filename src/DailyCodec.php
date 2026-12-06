<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

/** Exact unsigned LEB128 counters, delta-coded increasing account IDs, gzip. */
final class DailyCodec
{
    public const BLOCK_ROWS=8192;

    private static function encodeInt(int $n):string
    {
        if($n<0)throw new RuntimeException('Negative counter');
        $s='';
        while($n>=128){$s.=chr(($n&127)|128);$n>>=7;}
        return $s.chr($n);
    }

    private static function decodeInt(string $raw,int &$offset):int
    {
        $n=0;$shift=0;$len=strlen($raw);
        do{
            if($offset>=$len||$shift>=63)throw new RuntimeException('Malformed counter block');
            $b=ord($raw[$offset++]);
            $n|=($b&127)<<$shift;
            $shift+=7;
        }while($b&128);
        return $n;
    }

    public static function encode(array $rows):string
    {
        $last=0;$raw='';
        if(!$rows||count($rows)>self::BLOCK_ROWS)throw new RuntimeException('Invalid counter block size');
        foreach($rows as $row){
            $id=(int)$row[0];
            if($id<=$last||count($row)!==6)throw new RuntimeException('Invalid counter block order');
            $raw.=self::encodeInt($id-$last);$last=$id;
            for($i=1;$i<=5;$i++)$raw.=self::encodeInt((int)$row[$i]);
        }
        $compressed=gzencode($raw,6);
        if($compressed===false)throw new RuntimeException('Counter compression failed');
        return $compressed;
    }

    public static function decode(string $payload,int $count,int $first,int $last):array
    {
        if($count<1||$count>self::BLOCK_ROWS)throw new RuntimeException('Invalid counter block size');
        $raw=gzdecode($payload,self::BLOCK_ROWS*60);
        if($raw===false)throw new RuntimeException('Malformed gzip block');
        $offset=0;$id=0;$rows=[];
        for($j=0;$j<$count;$j++){
            $delta=self::decodeInt($raw,$offset);
            if($delta<1||$delta>PHP_INT_MAX-$id)throw new RuntimeException('Invalid account ID delta');
            $id+=$delta;$row=[$id];
            for($i=0;$i<5;$i++)$row[]=self::decodeInt($raw,$offset);
            if($row[1]<1||max(array_slice($row,2))>$row[1])throw new RuntimeException('Invalid event counters');
            $rows[]=$row;
        }
        if($offset!==strlen($raw)||$rows[0][0]!==$first||$id!==$last)throw new RuntimeException('Counter block metadata mismatch');
        return $rows;
    }
}
