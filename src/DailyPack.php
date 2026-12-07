<?php
declare(strict_types=1);
namespace CommitAtlas;

use PDO;
use RuntimeException;

/** Cold day blocks. Late arrivals remain in the SQL write buffer until packed. */
final class DailyPack
{
    private const COUNTS=['events','pushes','prs','issues','reviews'];

    private static function rows(array $block):array
    {
        return DailyCodec::decode($block['payload'],(int)$block['row_count'],(int)$block['first_actor'],(int)$block['last_actor']);
    }

    private static function insert(PDO $pdo,string $day,array $rows):int
    {
        $payload=DailyCodec::encode($rows);
        $s=$pdo->prepare('INSERT INTO daily_packs(day,first_actor,last_actor,row_count,payload) VALUES (?,?,?,?,?)');
        $s->bindValue(1,$day);$s->bindValue(2,$rows[0][0],PDO::PARAM_INT);
        $s->bindValue(3,$rows[count($rows)-1][0],PDO::PARAM_INT);
        $s->bindValue(4,count($rows),PDO::PARAM_INT);$s->bindValue(5,$payload,PDO::PARAM_LOB);
        $s->execute();
        return strlen($payload);
    }

    public static function pack(Database $db,int $seconds=120,int $maxRows=8000000,?string $before=null,bool $archiveDelta=false):array
    {
        $pdo=$db->pdo;$start=microtime(true);
        $before??=gmdate('Y-m-d',time()-2*86400);
        $packed=0;$blocks=0;$bytes=0;
        if($db->meta('api_base_generation')!==''||(!$archiveDelta&&$db->meta('archive_base_generation')!==''))
            throw new RuntimeException('Only the authoritative checkpoint can pack history');
        $pdo->exec('PRAGMA secure_delete=ON');
        $dayQuery=$pdo->prepare('SELECT day FROM daily WHERE day<? ORDER BY day LIMIT 1');
        $read=$pdo->prepare('SELECT actor_id,events,pushes,prs,issues,reviews FROM daily WHERE day=? ORDER BY actor_id LIMIT '.DailyCodec::BLOCK_ROWS);
        $delete=$pdo->prepare('DELETE FROM daily WHERE day=? AND actor_id BETWEEN ? AND ?');
        $done=false;
        while(!$done&&$packed<$maxRows&&microtime(true)-$start<$seconds){
            $pdo->beginTransaction();
            try{
                // Up to sixteen blocks per transaction. A failed transaction
                // leaves its original SQL rows intact; earlier groups stay committed.
                for($i=0;$i<16&&$packed<$maxRows&&microtime(true)-$start<$seconds;$i++){
                    $dayQuery->execute([$before]);$day=$dayQuery->fetchColumn();$dayQuery->closeCursor();
                    if($day===false){$done=true;break;}
                    $read->execute([$day]);$rows=$read->fetchAll(PDO::FETCH_NUM);$read->closeCursor();
                    $rows=array_map(static fn($r)=>array_map('intval',$r),$rows);
                    if(!$rows)throw new RuntimeException('Selected day is empty');
                    $size=self::insert($pdo,$day,$rows);
                    $delete->execute([$day,$rows[0][0],$rows[count($rows)-1][0]]);
                    if($delete->rowCount()!==count($rows))throw new RuntimeException('Counter block row count mismatch');
                    $packed+=count($rows);++$blocks;$bytes+=$size;
                }
                $pdo->commit();
            }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        }
        return ['packed_rows'=>$packed,'blocks'=>$blocks,'payload_bytes'=>$bytes,'elapsed_seconds'=>round(microtime(true)-$start,2)];
    }

    public static function applyRange(PDO $pdo,string $from,string $to,int $sign,string $schema='main'):void
    {
        if($from>=$to)return;
        if(!in_array($schema,['main','incoming'],true))throw new RuntimeException('Invalid pack schema');
        $q=$pdo->prepare("SELECT * FROM $schema.daily_packs WHERE day>=? AND day<? ORDER BY day,id");$q->execute([$from,$to]);
        $pdo->exec('CREATE TEMP TABLE IF NOT EXISTS pack_change(actor_id INTEGER PRIMARY KEY,events INTEGER,pushes INTEGER,prs INTEGER,issues INTEGER,reviews INTEGER)');
        $ins=$pdo->prepare('INSERT INTO pack_change VALUES (?,?,?,?,?,?)');
        while($block=$q->fetch()){
            $pdo->exec('DELETE FROM pack_change');
            foreach(self::rows($block) as $row)$ins->execute($row);
            if($sign===1){
                $pdo->exec('INSERT INTO rolling(actor_id,events,pushes,prs,issues,reviews) SELECT d.* FROM pack_change d JOIN actors a ON a.id=d.actor_id WHERE 1=1 ON CONFLICT(actor_id) DO UPDATE SET events=events+excluded.events,pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews');
            }else{
                $bad=$pdo->query('SELECT COUNT(*) FROM pack_change d JOIN actors a ON a.id=d.actor_id LEFT JOIN rolling r ON r.actor_id=d.actor_id WHERE r.actor_id IS NULL OR r.events<d.events OR r.pushes<d.pushes OR r.prs<d.prs OR r.issues<d.issues OR r.reviews<d.reviews')->fetchColumn();
                if((int)$bad!==0)throw new RuntimeException('Packed expiry would produce invalid counters');
                $assign=implode(',',array_map(static fn($c)=>"$c=rolling.$c-d.$c",self::COUNTS));
                $pdo->exec("UPDATE rolling SET $assign FROM pack_change d WHERE rolling.actor_id=d.actor_id");
            }
        }
        $q->closeCursor();unset($q,$ins);
        $pdo->exec('DROP TABLE pack_change');
    }

    public static function unpackDay(PDO $pdo,string $day):void
    {
        $q=$pdo->prepare('SELECT * FROM daily_packs WHERE day=? ORDER BY id');$q->execute([$day]);
        $ins=$pdo->prepare('INSERT INTO daily(actor_id,day,events,pushes,prs,issues,reviews) SELECT ?,?,?,?,?,?,? WHERE EXISTS(SELECT 1 FROM actors WHERE id=?) ON CONFLICT(actor_id,day) DO UPDATE SET events=events+excluded.events,pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews');
        while($block=$q->fetch()){
            foreach(self::rows($block) as [$id,$events,$pushes,$prs,$issues,$reviews])
                $ins->execute([$id,$day,$events,$pushes,$prs,$issues,$reviews,$id]);
        }
        $q->closeCursor();$pdo->prepare('DELETE FROM daily_packs WHERE day=?')->execute([$day]);
    }

    /** Honor existing opt-out semantics in packed history. */
    public static function excludeAccount(PDO $pdo,int $id):void
    {
        $q=$pdo->prepare('SELECT id FROM daily_packs WHERE first_actor<=? AND last_actor>=?');
        $q->execute([$id,$id]);$keys=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();
        $read=$pdo->prepare('SELECT * FROM daily_packs WHERE id=?');
        $del=$pdo->prepare('DELETE FROM daily_packs WHERE id=?');
        foreach($keys as $key){
            $read->execute([$key]);$block=$read->fetch();$read->closeCursor();
            $rows=self::rows($block);
            $keep=array_values(array_filter($rows,static fn($r)=>$r[0]!==$id));
            if(count($keep)===count($rows))continue;
            $del->execute([$key]);
            if($keep)self::insert($pdo,$block['day'],$keep);
        }
    }
}
