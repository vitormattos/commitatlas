<?php
declare(strict_types=1);

namespace CommitAtlas;

use PDO;
use RuntimeException;

/**
 * API workers receive a bounded queue, never the full event database.
 * Only the publisher owns the complete checkpoint. The generation marker
 * binds both the plan and its returned mutations to the same immutable base.
 */
final class MetricsDelta
{
    private const META=['users_since','rest_retry_at','graphql_retry_at','graphql_batch_v3','graphql_heavy_batch_v1',
        'last_discover','last_profiles','last_refresh','last_api_cycle','geo_state','geo_estimates','search_retry_at','last_geo'];
    private const ACTOR_COLUMNS='id,login,country,bot,seen_at,discovery,profile_at,metrics_at,next_attempt,failures,commits,contributions,all_contributions,status,window_start,window_end';

    private static function attach(PDO $pdo,string $name,string $path):void
    {
        if(!is_file($path))throw new RuntimeException('Missing API checkpoint file');
        $pdo->exec('ATTACH DATABASE '.$pdo->quote(realpath($path)).' AS '.$name);
    }

    private static function copyMeta(Database $source,Database $target):void
    {
        foreach(self::META as $key){
            $s=$source->pdo->prepare('SELECT value FROM meta WHERE key=?');
            $s->execute([$key]);
            if(($v=$s->fetchColumn())!==false)$target->setMeta($key,(string)$v);
        }
    }

    public static function plan(Database $base,string $path,int $profiles=8000,int $annual=12000):array
    {
        $generation=$base->meta('checkpoint_generation');
        if($generation==='')throw new RuntimeException('API plan requires a sealed checkpoint generation');
        if(file_exists($path))throw new RuntimeException('API plan already exists');
        $plan=new Database($path);
        $pdo=$base->pdo;
        $github=new GitHub($base,new Http());
        $now=time();
        // The next hourly cycle can become eligible while this checkpoint waits.
        // Include a bounded reserve of candidates, but let the worker recheck
        // actual deadlines before requesting anything.
        $ids=[];
        foreach([$now,$now+7200] as $at){
            foreach($github->profileCandidates($profiles,$at) as $row)$ids[(int)$row['id']]=true;
            $queues=$github->annualCandidates($annual,$at);
            foreach(array_slice($queues,0,5) as $queue)
                foreach($queue as $row)$ids[(int)$row['id']]=true;
        }
        $pdo->exec('CREATE TEMP TABLE IF NOT EXISTS api_selection(id INTEGER PRIMARY KEY)');
        $pdo->exec('DELETE FROM api_selection');
        $insert=$pdo->prepare('INSERT INTO api_selection VALUES (?)');
        $pdo->beginTransaction();
        try{
            foreach(array_keys($ids) as $id)$insert->execute([$id]);
            $pdo->commit();
        }catch(\Throwable $e){$pdo->rollBack();throw $e;}
        unset($insert);
        self::attach($pdo,'work',$path);
        try{
            $pdo->beginTransaction();
            $pdo->exec('CREATE TABLE work.api_planned(id INTEGER PRIMARY KEY)');
            $pdo->exec('INSERT INTO work.api_planned SELECT id FROM api_selection');
            $cols=self::ACTOR_COLUMNS;
            $pdo->exec("INSERT INTO work.actors($cols) SELECT $cols FROM main.actors WHERE id IN (SELECT id FROM api_selection)");
            $pdo->exec('INSERT INTO work.rolling(actor_id,events,pushes,prs,issues,reviews) SELECT actor_id,events,pushes,prs,issues,reviews FROM main.rolling WHERE actor_id IN (SELECT id FROM api_selection)');
            $pdo->exec('INSERT INTO work.actor_nodes SELECT * FROM main.actor_nodes WHERE actor_id IN (SELECT id FROM api_selection)');
            $pdo->exec('INSERT INTO work.metric_parts SELECT * FROM main.metric_parts WHERE actor_id IN (SELECT id FROM api_selection)');
            $pdo->exec('INSERT INTO work.suppressed SELECT * FROM main.suppressed');
            $pdo->commit();
        }catch(\Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }finally{
            $pdo->exec('DETACH DATABASE work');
            $pdo->exec('DROP TABLE api_selection');
        }
        self::copyMeta($base,$plan);
        $plan->setMeta('rolling_start',$base->meta('rolling_start'));
        $plan->setMeta('rolling_end',$base->meta('rolling_end'));
        $plan->setMeta('api_base_generation',$generation);
        $plan->setMeta('api_plan_created',gmdate('c'));
        // Journal only mutated API rows. These triggers exist solely in the
        // temporary work database, never in the complete production database.
        $plan->pdo->exec('CREATE TABLE api_dirty(id INTEGER PRIMARY KEY)');
        foreach(['actors'=>'id','actor_nodes'=>'actor_id','metric_parts'=>'actor_id'] as $table=>$key){
            foreach(['INSERT'=>'NEW','UPDATE'=>'NEW','DELETE'=>'OLD'] as $event=>$ref){
                $name='dirty_'.$table.'_'.strtolower($event);
                // Explicit UPSERT: conflict policy of outer statements may
                // otherwise override an INSERT OR IGNORE inside a trigger.
                $plan->pdo->exec("CREATE TRIGGER $name AFTER $event ON $table BEGIN INSERT INTO api_dirty VALUES ($ref.$key) ON CONFLICT(id) DO NOTHING; END");
            }
        }
        clearstatcache(true,$path);
        return ['planned'=>count($ids),'bytes'=>filesize($path),'generation'=>$generation];
    }

    public static function seal(Database $work,string $path):array
    {
        $generation=$work->meta('api_base_generation');
        if($generation==='')throw new RuntimeException('Not an API work plan');
        if(file_exists($path))throw new RuntimeException('API delta already exists');
        $delta=new Database($path);
        $pdo=$work->pdo;
        self::attach($pdo,'out',$path);
        try{
            $pdo->beginTransaction();
            $pdo->exec('CREATE TABLE out.api_planned(id INTEGER PRIMARY KEY)');
            $pdo->exec('INSERT INTO out.api_planned SELECT p.id FROM api_planned p JOIN api_dirty d ON d.id=p.id JOIN actors a ON a.id=p.id');
            $cols=self::ACTOR_COLUMNS;
            $pdo->exec("INSERT INTO out.actors($cols) SELECT $cols FROM main.actors WHERE id IN (SELECT id FROM api_dirty)");
            $pdo->exec('INSERT INTO out.actor_nodes SELECT * FROM main.actor_nodes WHERE actor_id IN (SELECT id FROM out.actors)');
            $pdo->exec('INSERT INTO out.metric_parts SELECT * FROM main.metric_parts WHERE actor_id IN (SELECT id FROM out.actors)');
            if($pdo->query("SELECT 1 FROM main.sqlite_master WHERE name='geo_verified'")->fetchColumn()){
                $pdo->exec("CREATE TABLE out.geo_verified(actor_id INTEGER PRIMARY KEY REFERENCES actors(id) ON DELETE CASCADE,login TEXT NOT NULL,country TEXT NOT NULL,checked_at TEXT NOT NULL,node_id TEXT NOT NULL)");
                $pdo->exec("INSERT INTO out.geo_verified SELECT g.* FROM main.geo_verified g JOIN out.actors a ON a.id=g.actor_id");
            }
            $pdo->commit();
        }catch(\Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }finally{$pdo->exec('DETACH DATABASE out');}
        self::copyMeta($work,$delta);
        $delta->setMeta('api_base_generation',$generation);
        $count=(int)$delta->pdo->query('SELECT COUNT(*) FROM actors')->fetchColumn();
        $planned=(int)$delta->pdo->query('SELECT COUNT(*) FROM api_planned')->fetchColumn();
        clearstatcache(true,$path);
        return ['changed_accounts'=>$count,'planned_changes'=>$planned,'discovered_accounts'=>$count-$planned,'bytes'=>filesize($path)];
    }

    public static function merge(Database $base,string $path):array
    {
        $pdo=$base->pdo;
        self::attach($pdo,'incoming',$path);
        try{
            if($pdo->query('PRAGMA incoming.quick_check')->fetchColumn()!=='ok')
                throw new RuntimeException('API delta integrity check failed');
            $generation=$base->meta('checkpoint_generation');
            $source=$pdo->query("SELECT value FROM incoming.meta WHERE key='api_base_generation'")->fetchColumn();
            if($generation===''||$source!==$generation||$base->meta('api_applied_generation')===$generation)
                throw new RuntimeException('API delta belongs to a different or already merged checkpoint');
            $pdo->beginTransaction();
            // A planned account had its full current API state copied into
            // the plan. If it no longer exists for a non-opt-out reason, fail.
            $missing=(int)$pdo->query('SELECT COUNT(*) FROM incoming.api_planned p LEFT JOIN incoming.actors a ON a.id=p.id WHERE a.id IS NULL')->fetchColumn();
            if($missing)throw new RuntimeException('Incomplete planned API delta');
            $invalid=(int)$pdo->query('SELECT COUNT(*) FROM incoming.api_planned p LEFT JOIN main.actors a ON a.id=p.id LEFT JOIN main.suppressed s ON s.id=p.id WHERE a.id IS NULL AND s.id IS NULL')->fetchColumn();
            if($invalid)throw new RuntimeException('API plan does not match the authoritative checkpoint');
            // Annual candidates are frozen BEFORE discovery. Newly enumerated accounts have no samples;
            // they may already exist outside the bounded plan in the base.
            // Do not overwrite their cached profile or contributions.
            $invalid=(int)$pdo->query("SELECT COUNT(*) FROM incoming.actors a WHERE NOT EXISTS (SELECT 1 FROM incoming.api_planned p WHERE p.id=a.id) AND (a.profile_at IS NOT NULL OR a.metrics_at IS NOT NULL OR a.commits IS NOT NULL OR a.contributions IS NOT NULL OR a.all_contributions IS NOT NULL OR a.failures<>0 OR a.next_attempt<>0 OR a.country<>'ZZ' OR a.status<>'pending' OR a.window_start IS NOT NULL OR a.window_end IS NOT NULL)")->fetchColumn();
            if($invalid)throw new RuntimeException('Unplanned API samples would overwrite cached state');
            $invalid=(int)$pdo->query('SELECT COUNT(*) FROM incoming.metric_parts m WHERE NOT EXISTS(SELECT 1 FROM incoming.api_planned p WHERE p.id=m.actor_id)')->fetchColumn();
            if($invalid)throw new RuntimeException('Unplanned partial API samples');
            $count=(int)$pdo->query('SELECT COUNT(*) FROM incoming.actors')->fetchColumn();
            $planned=(int)$pdo->query('SELECT COUNT(*) FROM incoming.api_planned')->fetchColumn();
            $cols=explode(',',self::ACTOR_COLUMNS);
            array_shift($cols);
            $assign=implode(',',array_map(static fn($c)=>"$c=d.$c",$cols));
            // Never INSERT OR REPLACE an actor: foreign keys would cascade
            // into daily/rolling data. Apply the API snapshot in-place.
            $pdo->exec("UPDATE main.actors SET $assign FROM incoming.actors d JOIN incoming.api_planned p ON p.id=d.id WHERE main.actors.id=d.id AND NOT EXISTS(SELECT 1 FROM main.suppressed s WHERE s.id=d.id)");
            $pdo->exec(<<<'SQL'
INSERT INTO main.actors(id,login,bot,seen_at,discovery)
SELECT d.id,d.login,d.bot,d.seen_at,d.discovery FROM incoming.actors d
WHERE NOT EXISTS(SELECT 1 FROM incoming.api_planned p WHERE p.id=d.id)
  AND NOT EXISTS(SELECT 1 FROM main.suppressed s WHERE s.id=d.id)
ON CONFLICT(id) DO UPDATE SET
login=CASE WHEN actors.profile_at IS NULL AND excluded.seen_at>=actors.seen_at THEN excluded.login ELSE actors.login END,
seen_at=MAX(actors.seen_at,excluded.seen_at),bot=MAX(actors.bot,excluded.bot)
SQL);
            // For planned changes, absence of a partial or node record
            // is meaningful (e.g. a completed sample clears partial fields).
            foreach(['metric_parts','actor_nodes'] as $table){
                $pdo->exec("DELETE FROM main.$table WHERE actor_id IN (SELECT id FROM incoming.api_planned)");
                $pdo->exec("INSERT INTO main.$table SELECT d.* FROM incoming.$table d JOIN main.actors a ON a.id=d.actor_id JOIN incoming.api_planned p ON p.id=d.actor_id");
            }
            $pdo->exec(<<<'SQL'
INSERT INTO main.actor_nodes(actor_id,node_id,resolve_required)
SELECT n.actor_id,n.node_id,0 FROM incoming.actor_nodes n JOIN main.actors a ON a.id=n.actor_id
WHERE n.node_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM incoming.api_planned p WHERE p.id=n.actor_id)
ON CONFLICT(actor_id) DO UPDATE SET node_id=excluded.node_id,resolve_required=0
SQL);
            if($pdo->query("SELECT 1 FROM incoming.sqlite_master WHERE name='geo_verified'")->fetchColumn()){
                $bad=(int)$pdo->query("SELECT COUNT(*) FROM incoming.geo_verified g LEFT JOIN incoming.actors a ON a.id=g.actor_id WHERE a.id IS NULL OR length(g.country)<>2 OR g.country GLOB '*[^A-Z]*' OR length(g.node_id)=0 OR length(g.node_id)>512 OR g.checked_at NOT GLOB '????-??-??T??:??:??Z'")->fetchColumn();
                if($bad)throw new RuntimeException('Invalid verified geo delta');
                GeoDiscovery::apply($base,'incoming');
            }
            // Only API-owned metadata is eligible to move. Never change the
            // archive cursor, rolling window, or base generation.
            foreach(self::META as $key){
                $s=$pdo->prepare('SELECT value FROM incoming.meta WHERE key=?');
                $s->execute([$key]);
                if(($v=$s->fetchColumn())!==false)$base->setMeta($key,(string)$v);
            }
            $base->setMeta('api_applied_generation',$generation);
            $stats=['changed_accounts'=>$count,'planned_changes'=>$planned,'discovery_rows'=>$count-$planned,'delta_bytes'=>filesize($path)];
            $base->setMeta('last_api_merge',json_encode($stats,JSON_THROW_ON_ERROR));
            $pdo->commit();
            return $stats;
        }catch(\Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }finally{
            unset($s);
            $pdo->exec('DETACH DATABASE incoming');
        }
    }
}
