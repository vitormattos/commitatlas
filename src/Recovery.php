<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

/** Seal durable work only after its producer completed; bind it to the exact base artifact. */
final class Recovery
{
    private static function open(string $path,string $kind,string $base):Database
    {
        if(!is_file($path)||!in_array($kind,['archive','api'],true)||!preg_match('/^[0-9]+$/D',$base))
            throw new RuntimeException('Invalid delta recovery metadata');
        $db=new Database($path);
        if($db->pdo->query('PRAGMA quick_check')->fetchColumn()!=='ok'||
            (int)$db->pdo->query('SELECT COUNT(*) FROM pragma_foreign_key_check')->fetchColumn()!==0)
            throw new RuntimeException('Delta failed integrity checks');
        if($kind==='archive'&&$db->meta('last_collect')==='')throw new RuntimeException('Archive delta was not completed');
        if($kind==='api'&&$db->meta('api_base_generation')==='')throw new RuntimeException('API delta has no generation');
        return $db;
    }

    public static function stamp(string $path,string $kind,string $base):void
    {
        $db=self::open($path,$kind,$base);
        $db->setMeta('recovery_protocol','1');
        $db->setMeta('recovery_kind',$kind);
        $db->setMeta('recovery_base_artifact',$base);
    }

    public static function verify(string $path,string $kind,string $base):void
    {
        $db=self::open($path,$kind,$base);
        if($db->meta('recovery_protocol')!=='1'||$db->meta('recovery_kind')!==$kind||$db->meta('recovery_base_artifact')!==$base)
            throw new RuntimeException('Delta belongs to a different pinned artifact or recovery protocol');
    }
}
