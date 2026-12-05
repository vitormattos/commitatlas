<?php
declare(strict_types=1);

namespace CommitAtlas;

/** Per-content versions without duplicating any published ranking or profile. */
final class AssetVersions
{
    public const BLOCK_SIZE=128;
    private array $groups=[];

    public static function group(string $path):?string
    {
        if(preg_match('~^rank/([A-Za-z0-9]+)/([a-z_]+)/(\\d+)\\.json$~D',$path,$m)){
            $number=(int)$m[3];
            if($number<1)return null;
            return "rank/$m[1]/$m[2]/".intdiv($number-1,self::BLOCK_SIZE);
        }
        if(preg_match('~^rank/([A-Za-z0-9]+)/[a-z_-]+\\.json$~D',$path,$m)){
            return "rank/$m[1]/index";
        }
        if(preg_match('~^users/([0-9a-f]{2,4})\\.json$~D',$path,$m)){
            return 'users/'.substr($m[1],0,max(1,strlen($m[1])-2));
        }
        return null;
    }

    public static function digest(string $plain):string
    {
        // 128 bits of SHA-256 is ample for content-version identity. The
        // browser checks the decoded bytes, including transparently decoded gzip.
        return substr(hash('sha256',$plain),0,32);
    }

    public function add(string $path,string $digest):void
    {
        $group=self::group($path);
        if($group!==null)$this->groups[$group][basename($path)]= $digest;
    }

    public function catalogs(callable $write):array
    {
        $result=[];
        ksort($this->groups,SORT_STRING);
        foreach($this->groups as $group=>$versions){
            ksort($versions,SORT_STRING);
            // Inline the small groups to avoid a second round-trip when
            // rendering the first page of a small regional ranking.
            $result[$group]=count($versions)<=8?$versions:$write("versions/$group.json",$versions);
        }
        return $result;
    }
}
