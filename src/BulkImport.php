<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

final class BulkImport
{
    /** Import identities only from an independently obtained, aggregated public dataset. */
    public function __construct(private readonly Database $db) {}

    public function users(string $path,string $source): array
    {
        if(!is_file($path)||!preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/D',$source)){
            throw new RuntimeException('Invalid bulk import file or source');
        }
        $sha=hash_file('sha256',$path);
        if($this->db->meta('bulk_'.$sha)!=='')return ['already_imported'=>true,'sha256'=>$sha];
        $file=fopen($path,'rb');
        if($file===false)throw new RuntimeException('Cannot open bulk import');
        $statement=$this->db->actorStatement();
        $count=0;
        $pdo=$this->db->pdo;
        $pdo->beginTransaction();
        try{
            while(($line=fgets($file))!==false){
                $row=json_decode($line,true,512,JSON_THROW_ON_ERROR);
                $id=filter_var($row['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $login=$row['login']??null;
                $seen=$row['seen_at']??null;
                if($id===false || !is_string($login)||!preg_match('/^[A-Za-z0-9_-]+(?:\[bot\])?$/D',$login)
                    || !is_string($seen)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$seen)){
                    throw new RuntimeException('Invalid identity at line '.($count+1));
                }
                $statement->execute(['id'=>$id,'login'=>$login,'bot'=>(int)str_ends_with(strtolower($login),'[bot]'),'seen'=>$seen,'source'=>$source]);
                ++$count;
            }
            if(!feof($file))throw new RuntimeException('Incomplete bulk import');
            $result=['source'=>$source,'rows'=>$count,'sha256'=>$sha];
            $this->db->setMeta('bulk_'.$sha,json_encode($result,JSON_THROW_ON_ERROR));
            $pdo->commit();
            return $result;
        }catch(\Throwable $e){
            $pdo->rollBack();
            throw $e;
        }finally{
            fclose($file);
        }
    }
}
