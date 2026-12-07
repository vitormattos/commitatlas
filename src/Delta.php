<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

/**
 * Independent archive workers can prepare a delta while a single API worker
 * enriches the base checkpoint. Merge only disjoint hours in one transaction.
 */
final class Delta
{
    public static function plan(Database $base,string $path): array
    {
        if(file_exists($path))throw new RuntimeException('Plan output must not exist');
        $plan=new Database($path);
        // The archive worker only needs these small tables. Do not transport the actor history.
        $plan->pdo->beginTransaction();
        try{
            foreach(['hours','archive_stats','review_hours','archive_reconciliations','archive_failures','suppressed'] as $table){
                $read=$base->pdo->query('SELECT * FROM '.$table);
                $insert=null;
                while($row=$read->fetch()){
                    $insert??=$plan->pdo->prepare('INSERT INTO '.$table.' VALUES ('.implode(',',array_fill(0,count($row),'?')).')');
                    $insert->execute(array_values($row));
                }
            }
            $plan->pdo->commit();
        }catch(\Throwable $e){
            $plan->pdo->rollBack();
            throw $e;
        }
        $plan->setMeta('last_archive_full',$base->meta('last_archive_full','{}'));
        $generation=$base->meta('checkpoint_generation');
        if($generation!=='')$plan->setMeta('archive_base_generation',$generation);
        return ['hours'=>(int)$plan->pdo->query('SELECT COUNT(*) FROM hours')->fetchColumn(),'bytes'=>filesize($path)];
    }

    public static function create(Database $base,string $path,array $targets): Database
    {
        if(file_exists($path))throw new RuntimeException('Delta output must not exist');
        $delta=new Database($path);
        $generation=$base->meta('archive_base_generation',$base->meta('checkpoint_generation'));
        if($generation!=='')$delta->setMeta('archive_base_generation',$generation);
        $delta->suppress(array_map('intval',$base->pdo->query('SELECT id FROM suppressed')->fetchAll(\PDO::FETCH_COLUMN)));
        $read=$base->pdo->prepare('SELECT failures,next_attempt FROM archive_failures WHERE hour=?');
        $write=$delta->pdo->prepare('INSERT INTO archive_failures VALUES (?,?,?)');
        foreach($targets as $hour){
            $read->execute([$hour]);
            if($row=$read->fetch())$write->execute([$hour,$row['failures'],$row['next_attempt']]);
        }
        return $delta;
    }

    public static function merge(Database $base,string $path): array
    {
        if(!is_file($path))throw new RuntimeException('Missing archive delta');
        $base->syncRolling();
        $pdo=$base->pdo;
        $pdo->exec('ATTACH DATABASE '.$pdo->quote(realpath($path)).' AS incoming');
        try{
            if($pdo->query('PRAGMA incoming.quick_check')->fetchColumn()!=='ok')throw new RuntimeException('Archive delta integrity check failed');
            $expected=$base->meta('archive_base_generation',$base->meta('checkpoint_generation'));
            $source=$pdo->query("SELECT value FROM incoming.meta WHERE key='archive_base_generation'")->fetchColumn();
            // Existing pre-migration plans lack this marker; the workflow's
            // exact base artifact seal still applies to those deltas.
            if($expected!==''&&$source!==false&&$source!==$expected)
                throw new RuntimeException('Archive delta belongs to a different checkpoint generation');
            $pdo->beginTransaction();
            if((int)$pdo->query('SELECT COUNT(*) FROM incoming.hours i JOIN main.hours m ON m.hour=i.hour')->fetchColumn()!==0){
                throw new RuntimeException('Archive delta overlaps existing hours; refusing to double-count');
            }
            $count=(int)$pdo->query('SELECT COUNT(*) FROM incoming.hours')->fetchColumn();
            $hasPacks=(bool)$pdo->query("SELECT 1 FROM incoming.sqlite_master WHERE name='daily_packs'")->fetchColumn();
            $hasPacks=$hasPacks&&(int)$pdo->query('SELECT COUNT(*) FROM incoming.daily_packs')->fetchColumn()>0;
            $pdo->exec(<<<'SQL'
INSERT INTO main.actors(id,login,bot,seen_at,discovery)
SELECT a.id,a.login,a.bot,a.seen_at,a.discovery FROM incoming.actors a
WHERE NOT EXISTS (SELECT 1 FROM main.suppressed s WHERE s.id=a.id)
ON CONFLICT(id) DO UPDATE SET
login=CASE WHEN actors.profile_at IS NULL AND excluded.seen_at>=actors.seen_at THEN excluded.login ELSE actors.login END,
seen_at=MAX(actors.seen_at,excluded.seen_at),bot=MAX(actors.bot,excluded.bot)
SQL);
            $pdo->exec(<<<'SQL'
INSERT INTO main.daily(actor_id,day,events,pushes,prs,issues,reviews)
SELECT d.actor_id,d.day,d.events,d.pushes,d.prs,d.issues,d.reviews
FROM incoming.daily d JOIN main.actors a ON a.id=d.actor_id WHERE 1=1
ON CONFLICT(actor_id,day) DO UPDATE SET events=events+excluded.events,
pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews
SQL);
            $start=$base->meta('rolling_start');$end=$base->meta('rolling_end');
            $sourceStart=$pdo->query("SELECT value FROM incoming.meta WHERE key='rolling_start'")->fetchColumn();
            $sourceEnd=$pdo->query("SELECT value FROM incoming.meta WHERE key='rolling_end'")->fetchColumn();
            if($sourceStart===$start&&$sourceEnd===$end){
                // Reuse exact materialized rolling counts rather than regroup
                // millions of incoming daily rows with the same window.
                $pdo->exec(<<<'SQL'
INSERT INTO main.rolling(actor_id,events,pushes,prs,issues,reviews)
SELECT d.actor_id,d.events,d.pushes,d.prs,d.issues,d.reviews FROM incoming.rolling d JOIN main.actors a ON a.id=d.actor_id WHERE 1=1
ON CONFLICT(actor_id) DO UPDATE SET events=events+excluded.events,
pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews
SQL);
            }else{
                $r=$pdo->prepare(<<<'SQL'
INSERT INTO main.rolling(actor_id,events,pushes,prs,issues,reviews)
SELECT d.actor_id,SUM(d.events),SUM(d.pushes),SUM(d.prs),SUM(d.issues),SUM(d.reviews)
FROM incoming.daily d JOIN main.actors a ON a.id=d.actor_id WHERE d.day>=? AND d.day<? GROUP BY d.actor_id
ON CONFLICT(actor_id) DO UPDATE SET events=events+excluded.events,
pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews
SQL);
                $r->execute([$start,$end]);
                if($hasPacks)DailyPack::applyRange($pdo,$start,$end,1,'incoming');
            }
            if($hasPacks){
                $q=$pdo->prepare('INSERT INTO main.daily_packs(day,first_actor,last_actor,row_count,payload) SELECT day,first_actor,last_actor,row_count,payload FROM incoming.daily_packs WHERE day>=?');
                $q->execute([$start]);unset($q);
                // A suppression added after the delta was prepared must also
                // be removed from its copied blocks, not just the actor table.
                $newSuppressed=$pdo->query('SELECT id FROM main.suppressed EXCEPT SELECT id FROM incoming.suppressed')->fetchAll(\PDO::FETCH_COLUMN);
                foreach($newSuppressed as $id)DailyPack::excludeAccount($pdo,(int)$id);
            }
            $pdo->exec('INSERT INTO main.hours SELECT * FROM incoming.hours');
            if($pdo->query("SELECT 1 FROM incoming.sqlite_master WHERE name='archive_samples'")->fetchColumn() &&
                !$pdo->query('SELECT id FROM main.suppressed EXCEPT SELECT id FROM incoming.suppressed LIMIT 1')->fetchColumn())
                $pdo->exec('INSERT INTO main.archive_samples SELECT * FROM incoming.archive_samples');
            $pdo->exec('INSERT INTO main.archive_stats SELECT * FROM incoming.archive_stats');
            $pdo->exec('INSERT INTO main.review_hours SELECT * FROM incoming.review_hours');
            $pdo->exec('DELETE FROM main.archive_failures WHERE hour IN (SELECT hour FROM incoming.hours)');
            $pdo->exec(<<<'SQL'
INSERT INTO main.archive_failures SELECT f.* FROM incoming.archive_failures f
WHERE NOT EXISTS (SELECT 1 FROM main.hours h WHERE h.hour=f.hour)
ON CONFLICT(hour) DO UPDATE SET failures=excluded.failures,next_attempt=excluded.next_attempt
SQL);
            $last=$pdo->query("SELECT value FROM incoming.meta WHERE key='last_collect'")->fetchColumn();
            if($last!==false)$base->setMeta('last_collect',(string)$last);
            $full=$pdo->query("SELECT value FROM incoming.meta WHERE key='last_archive_full'")->fetchColumn();
            if($full!==false)$base->setMeta('last_archive_full',(string)$full);
            $pdo->commit();
            return ['merged_hours'=>$count,'accounts'=>(int)$pdo->query('SELECT COUNT(*) FROM actors')->fetchColumn()];
        }catch(\Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }finally{
            // Release the last statement before detaching the incoming database.
            unset($r);
            $pdo->exec('DETACH DATABASE incoming');
        }
    }
}
