<?php
declare(strict_types=1);
namespace CommitAtlas;

use PDO;
use RuntimeException;

/**
 * One bounded logical delta from a full parent. Never journal a cold-storage
 * migration or a repair: those require a new consolidated checkpoint.
 * The producer replays the candidate and compares every logical table row.
 */
final class CheckpointJournal
{
    private const TABLES=[
        'actors'=>'id','rolling'=>'actor_id','daily'=>'actor_id,day',
        'daily_packs'=>'id','hours'=>'hour','archive_stats'=>'hour',
        'archive_samples'=>'hour','review_hours'=>'hour',
        'archive_reconciliations'=>'hour','archive_failures'=>'hour',
        'actor_nodes'=>'actor_id','metric_parts'=>'actor_id','suppressed'=>'id','meta'=>'key',
    ];

    public static function signature(Database $db):string
    {
        $hash=hash_init('sha256');
        foreach(self::TABLES as $table=>$order){
            hash_update($hash,$table."\n");
            $stmt=$db->pdo->query("SELECT * FROM $table ORDER BY $order");
            // Serialization preserves the lengths/types of both BLOB and
            // textual fields, including null and zero; no raw rows retained.
            while($row=$stmt->fetch(PDO::FETCH_NUM))hash_update($hash,serialize($row)."\n");
            $stmt->closeCursor();
        }
        return hash_final($hash);
    }

    private static function info(string $path):array
    {
        if(!is_file($path)||is_link($path))throw new RuntimeException('Missing journal component');
        return ['bytes'=>filesize($path),'sha256'=>hash_file('sha256',$path)];
    }

    private static function validate(array $journal):void
    {
        foreach(['parent_run','parent_artifact','clock'] as $key)
            if(!isset($journal[$key])||!is_int($journal[$key])||$journal[$key]<1)
                throw new RuntimeException('Invalid journal '.$key);
        foreach(['parent_generation','generation'] as $key)
            if(!is_string($journal[$key]??null)||!preg_match('/^[a-f0-9]{32}$/D',$journal[$key]))
                throw new RuntimeException('Invalid journal generation');
        if(($journal['version']??null)!==1||$journal['generation']===$journal['parent_generation']||
            !is_string($journal['signature']??null)||!preg_match('/^[a-f0-9]{64}$/D',$journal['signature'])||
            !is_string($journal['revision']??null)||!preg_match('/^[a-f0-9]{40}$/D',$journal['revision'])||
            $journal['clock']<1167609600||$journal['clock']>time()+300)
            throw new RuntimeException('Invalid journal manifest');
    }

    public static function replay(string $base,string $dir,array $journal):void
    {
        self::validate($journal);
        foreach(['archive','api'] as $kind){
            $path="$dir/$kind.sqlite";
            if(self::info($path)!==($journal['files'][$kind]??null))throw new RuntimeException('Journal checksum mismatch: '.$kind);
            Recovery::verify($path,$kind,(string)$journal['parent_artifact']);
        }
        $oldClock=getenv('ATLAS_REPLAY_NOW');$oldDefer=getenv('ATLAS_DEFER_VACUUM');
        putenv('ATLAS_REPLAY_NOW='.$journal['clock']);putenv('ATLAS_DEFER_VACUUM=1');
        try{
            $db=new Database($base);
            if($db->meta('checkpoint_generation')!==$journal['parent_generation'])
                throw new RuntimeException('Journal parent generation mismatch');
            if($db->pdo->query('PRAGMA quick_check')->fetchColumn()!=='ok')throw new RuntimeException('Journal parent integrity failure');
            MetricsDelta::merge($db,"$dir/api.sqlite");
            Delta::merge($db,"$dir/archive.sqlite");
            $db->compact();
            $db->setMeta('checkpoint_generation',$journal['generation']);
            if($db->pdo->query('PRAGMA quick_check')->fetchColumn()!=='ok'||!hash_equals($journal['signature'],self::signature($db)))
                throw new RuntimeException('Journal replay did not reproduce the exact logical checkpoint');
        }finally{
            $oldClock===false?putenv('ATLAS_REPLAY_NOW'):putenv('ATLAS_REPLAY_NOW='.$oldClock);
            $oldDefer===false?putenv('ATLAS_DEFER_VACUUM'):putenv('ATLAS_DEFER_VACUUM='.$oldDefer);
        }
    }

    public static function build(string $base,string $target,string $archive,string $api,string $dir,
        int $parentRun,int $parentArtifact,int $parentBytes,int $clock,string $revision):array
    {
        if(file_exists($dir)||!is_file($base)||!is_file($target)||realpath($base)===realpath($target))
            throw new RuntimeException('Invalid journal staging paths');
        // Even uncompressed mutations must be much smaller than the last
        // compressed full checkpoint. Otherwise consolidation is cheaper.
        if($parentBytes<1||filesize($archive)+filesize($api)>$parentBytes*0.25)
            throw new RuntimeException('Logical journal would not provide meaningful transfer savings');
        $parent=new Database($base);$current=new Database($target);
        $journal=['version'=>1,'parent_run'=>$parentRun,'parent_artifact'=>$parentArtifact,
            'parent_generation'=>$parent->meta('checkpoint_generation'),'generation'=>$current->meta('checkpoint_generation'),
            'clock'=>$clock,'revision'=>$revision,'signature'=>self::signature($current),
            'files'=>['archive'=>self::info($archive),'api'=>self::info($api)]];
        self::validate($journal);
        unset($parent,$current);
        if(!mkdir($dir,0700,true))throw new RuntimeException('Cannot create journal directory');
        try{
            foreach(['archive'=>$archive,'api'=>$api] as $kind=>$file)
                if(!copy($file,"$dir/$kind.sqlite"))throw new RuntimeException('Cannot stage journal component');
            // This is a disposable parent copy, never the live checkpoint.
            self::replay($base,$dir,$journal);
            $payload=json_encode($journal,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
            if(file_put_contents("$dir/checkpoint-journal.json",$payload)!==strlen($payload))
                throw new RuntimeException('Cannot write journal manifest');
            return ['verified'=>true,'bytes'=>strlen($payload)+$journal['files']['archive']['bytes']+$journal['files']['api']['bytes'],
                'parent_artifact'=>$parentArtifact,'generation'=>$journal['generation']];
        }catch(\Throwable $e){
            foreach(glob("$dir/*")?:[] as $file)unlink($file);
            rmdir($dir);
            throw $e;
        }
    }
}
