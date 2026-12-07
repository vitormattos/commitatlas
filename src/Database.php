<?php
declare(strict_types=1);

namespace CommitAtlas;

use PDO;
use RuntimeException;

final class Database
{
    public readonly PDO $pdo;

    public function __construct(string $file)
    {
        if ($file !== ':memory:' && !is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        $this->pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000; PRAGMA temp_store = FILE; PRAGMA cache_size = -32768;');
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS actors (
    id INTEGER PRIMARY KEY, login TEXT NOT NULL, country TEXT NOT NULL DEFAULT 'ZZ',
    bot INTEGER NOT NULL DEFAULT 0, seen_at TEXT NOT NULL, discovery TEXT NOT NULL,
    profile_at TEXT, metrics_at TEXT, next_attempt INTEGER NOT NULL DEFAULT 0,
    failures INTEGER NOT NULL DEFAULT 0, commits INTEGER, contributions INTEGER,
    all_contributions INTEGER, status TEXT NOT NULL DEFAULT 'pending',
    window_start TEXT, window_end TEXT
);

CREATE TABLE IF NOT EXISTS daily (
    actor_id INTEGER NOT NULL REFERENCES actors(id) ON DELETE CASCADE,
    day TEXT NOT NULL, events INTEGER NOT NULL, pushes INTEGER NOT NULL,
    prs INTEGER NOT NULL, issues INTEGER NOT NULL, reviews INTEGER NOT NULL,
    PRIMARY KEY(actor_id, day)
) WITHOUT ROWID;
CREATE INDEX IF NOT EXISTS daily_day ON daily(day);
CREATE TABLE IF NOT EXISTS daily_packs (
    id INTEGER PRIMARY KEY, day TEXT NOT NULL, first_actor INTEGER NOT NULL,
    last_actor INTEGER NOT NULL, row_count INTEGER NOT NULL, payload BLOB NOT NULL
);
CREATE INDEX IF NOT EXISTS daily_packs_day ON daily_packs(day);
CREATE TABLE IF NOT EXISTS hours (
    hour TEXT PRIMARY KEY, source TEXT NOT NULL, events INTEGER NOT NULL,
    bytes INTEGER NOT NULL, sha256 TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS rolling (
    actor_id INTEGER PRIMARY KEY REFERENCES actors(id) ON DELETE CASCADE,
    events INTEGER NOT NULL, pushes INTEGER NOT NULL, prs INTEGER NOT NULL,
    issues INTEGER NOT NULL, reviews INTEGER NOT NULL,
    score INTEGER GENERATED ALWAYS AS (pushes+prs+issues+reviews) STORED
);
CREATE INDEX IF NOT EXISTS rolling_priority ON rolling(score DESC);
CREATE INDEX IF NOT EXISTS actors_pending_active ON actors(seen_at DESC) WHERE metrics_at IS NULL AND failures=0 AND seen_at>'1970-01-01T00:00:00Z';
CREATE INDEX IF NOT EXISTS actors_sample_age ON actors(COALESCE(window_end,metrics_at)) WHERE metrics_at IS NOT NULL;
CREATE INDEX IF NOT EXISTS actors_country_pending ON actors(country) WHERE country<>'ZZ' AND metrics_at IS NULL AND failures=0;
CREATE TABLE IF NOT EXISTS archive_stats (
    hour TEXT PRIMARY KEY REFERENCES hours(hour) ON DELETE CASCADE,
    raw_lines INTEGER NOT NULL, invalid INTEGER NOT NULL, duplicates INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS archive_samples (
    hour TEXT PRIMARY KEY REFERENCES hours(hour) ON DELETE CASCADE,
    payload BLOB NOT NULL
);
CREATE TABLE IF NOT EXISTS review_hours (
    hour TEXT PRIMARY KEY REFERENCES hours(hour) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS archive_reconciliations (
    hour TEXT PRIMARY KEY REFERENCES hours(hour) ON DELETE CASCADE,
    original_sha256 TEXT NOT NULL, original_events INTEGER NOT NULL,
    original_bytes INTEGER NOT NULL, mirror_sha256 TEXT NOT NULL,
    mirror_events INTEGER NOT NULL, mirror_bytes INTEGER NOT NULL,
    reconciled_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS archive_failures (
    hour TEXT PRIMARY KEY, failures INTEGER NOT NULL, next_attempt INTEGER NOT NULL
);
-- Opaque GitHub-provided IDs, acquired only during existing queries.
CREATE TABLE IF NOT EXISTS actor_nodes (
    actor_id INTEGER PRIMARY KEY REFERENCES actors(id) ON DELETE CASCADE,
    node_id TEXT,
    resolve_required INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS metric_parts (
    actor_id INTEGER PRIMARY KEY REFERENCES actors(id) ON DELETE CASCADE,
    window_start TEXT NOT NULL, window_end TEXT NOT NULL,
    commits INTEGER, restricted INTEGER, calendar INTEGER,
    updated_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS actors_retry_due ON actors(next_attempt) WHERE failures>0;
CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS suppressed (id INTEGER PRIMARY KEY);
SQL);
    }

    public static function clock():int
    {
        $value=getenv('ATLAS_REPLAY_NOW');
        if($value===false||$value==='')return time();
        if(!ctype_digit($value)||(int)$value<1167609600||(int)$value>time()+300)throw new RuntimeException('Invalid replay clock');
        return (int)$value;
    }

    public function syncRolling(?string $start=null,?string $end=null): void
    {
        // API workers carry only a bounded score snapshot, not daily history.
        if($this->meta('api_base_generation')!=='')return;
        $end??=gmdate('Y-m-d',self::clock());
        $start??=(new \DateTimeImmutable($end.'T00:00:00Z'))->modify('-365 days')->format('Y-m-d');
        $end=max($start,$end);
        $previous=$this->meta('rolling_start','');
        $previousEnd=$this->meta('rolling_end','');
        if($previous===$start&&$previousEnd===$end)return;
        $pdo=$this->pdo;
        $pdo->beginTransaction();
        try{
            if($previous===''){
                $pdo->exec('DELETE FROM rolling');
                $this->applyRange($start,$end,1);
            }else{
                // Legacy checkpoints included the incomplete current day.
                // Remove it without recalculating the entire annual aggregate.
                $oldEnd=$previousEnd!==''?$previousEnd:'9999-12-31';
                $this->applyRange($previous,min($start,$oldEnd),-1);
                $this->applyRange(max($end,$previous),$oldEnd,-1);
                $this->applyRange($start,min($previous,$end),1);
                $this->applyRange(max($oldEnd,$start),$end,1);
            }
            $pdo->exec('DELETE FROM rolling WHERE events=0');
            $this->setMeta('rolling_start',$start);
            $this->setMeta('rolling_end',$end);
            $pdo->commit();
        }catch(\Throwable $e){$pdo->rollBack();throw $e;}
    }

    private function applyRange(string $from,string $to,int $sign):void
    {
        if($from>=$to)return;
        $pdo=$this->pdo;
        if($sign===1){
            $stmt=$pdo->prepare('INSERT INTO rolling(actor_id,events,pushes,prs,issues,reviews) SELECT actor_id,SUM(events),SUM(pushes),SUM(prs),SUM(issues),SUM(reviews) FROM daily WHERE day>=? AND day<? GROUP BY actor_id ON CONFLICT(actor_id) DO UPDATE SET events=events+excluded.events,pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews');
        }else{
            $stmt=$pdo->prepare('WITH expired AS (SELECT actor_id,SUM(events) AS events,SUM(pushes) AS pushes,SUM(prs) AS prs,SUM(issues) AS issues,SUM(reviews) AS reviews FROM daily WHERE day>=? AND day<? GROUP BY actor_id) UPDATE rolling SET events=rolling.events-expired.events,pushes=rolling.pushes-expired.pushes,prs=rolling.prs-expired.prs,issues=rolling.issues-expired.issues,reviews=rolling.reviews-expired.reviews FROM expired WHERE expired.actor_id=rolling.actor_id');
        }
        $stmt->execute([$from,$to]);$stmt->closeCursor();
        DailyPack::applyRange($pdo,$from,$to,$sign);
    }

    /**
     * Rowid tables already append their integer primary key to secondary
     * indexes. Keep the deterministic ascending tie-break without storing
     * the explicit id a second time. Restore a sparse pending-ID index
     * only when outstanding accounts are no longer the dense population.
     */
    private function compactIndexes():bool
    {
        $pdo=$this->pdo;$changed=false;
        $indexes=[
            'rolling_priority'=>'CREATE INDEX rolling_priority ON rolling(score DESC)',
            'actors_pending_active'=>"CREATE INDEX actors_pending_active ON actors(seen_at DESC) WHERE metrics_at IS NULL AND failures=0 AND seen_at>'1970-01-01T00:00:00Z'",
            'actors_sample_age'=>'CREATE INDEX actors_sample_age ON actors(COALESCE(window_end,metrics_at)) WHERE metrics_at IS NOT NULL',
            'actors_retry_due'=>'CREATE INDEX actors_retry_due ON actors(next_attempt) WHERE failures>0',
        ];
        foreach($indexes as $name=>$sql){
            if(count($pdo->query("PRAGMA index_info($name)")->fetchAll())>1){
                $pdo->exec("DROP INDEX $name");
                $pdo->exec($sql);
                $changed=true;
            }
        }
        $density=$pdo->query('SELECT COUNT(*) AS total,COALESCE(SUM(metrics_at IS NULL AND failures=0),0) AS pending FROM actors')->fetch();
        $total=(int)$density['total'];$pending=(int)$density['pending'];
        $indexed=(bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='index' AND name='actors_pending_id'")->fetchColumn();
        if($indexed && ($total===0||$pending>0.7*$total)){
            $pdo->exec('DROP INDEX actors_pending_id');$changed=true;
        }elseif(!$indexed && $total>=1000 && $pending<0.5*$total){
            $pdo->exec('CREATE INDEX actors_pending_id ON actors(id) WHERE metrics_at IS NULL AND failures=0');$changed=true;
        }
        return $changed;
    }

    /**
     * Keep only data needed for the current display and incremental refresh.
     * Expire daily rows only after the rolling counters have been adjusted.
     */
    public function compact(): array
    {
        $this->syncRolling();
        $start=$this->meta('rolling_start');
        $floor=(new \DateTimeImmutable($start.'T00:00:00Z'))->modify('-1 day')->format('Y-m-d\\TH:i:s\\Z');
        $pdo=$this->pdo;
        $pdo->beginTransaction();
        try{
            $stmt=$pdo->prepare('DELETE FROM daily WHERE day<?');$stmt->execute([$start]);$days=$stmt->rowCount();
            $stmt=$pdo->prepare('DELETE FROM daily_packs WHERE day<?');$stmt->execute([$start]);$expiredPacks=$stmt->rowCount();
            $stmt=$pdo->prepare("UPDATE actors SET commits=NULL,contributions=NULL,all_contributions=NULL,metrics_at=NULL,window_start=NULL,window_end=NULL,status='pending' WHERE metrics_at IS NOT NULL AND COALESCE(window_end,metrics_at)<?");
            $stmt->execute([$start.'T00:00:00Z']);$expiredSamples=$stmt->rowCount();
            $stmt=$pdo->prepare('DELETE FROM hours WHERE hour<?');$stmt->execute([$floor]);$hours=$stmt->rowCount();
            $stmt=$pdo->prepare('DELETE FROM archive_failures WHERE hour<?');$stmt->execute([$floor]);
            $stmt=$pdo->prepare('DELETE FROM metric_parts WHERE window_end<?');
            $stmt->execute([gmdate('Y-m-d\\TH:i:s\\Z',self::clock()-7*86400)]);
            $pdo->exec('DROP TABLE IF EXISTS snapshots');
            $pdo->exec('DROP INDEX IF EXISTS actors_measured_age');
            $pdo->exec('DROP INDEX IF EXISTS actors_queue');
            $pdo->exec('DROP INDEX IF EXISTS actors_unmeasured_seen');
            $indexChanged=$this->compactIndexes();
            $pdo->commit();
        }catch(\Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }
        $pages=(int)$pdo->query('PRAGMA page_count')->fetchColumn();
        $free=(int)$pdo->query('PRAGMA freelist_count')->fetchColumn();
        // Reclaim disk only when meaningful; never rewrite the entire DB each run.
        $file=$pdo->query('PRAGMA database_list')->fetch()['file']??'';
        $bytes=$pages*(int)$pdo->query('PRAGMA page_size')->fetchColumn();
        $disk=$file!==''?disk_free_space(dirname($file)):false;
        $vacuum=$pages>0 && $free>1024 && $free/$pages>($indexChanged?0.05:0.15)
            && $disk!==false && $disk>2*$bytes+1024*1024*1024;
        if($vacuum&&getenv('ATLAS_DEFER_VACUUM')!=='1')$pdo->exec('VACUUM');
        elseif(getenv('ATLAS_DEFER_VACUUM')==='1')$vacuum=false;
        $pdo->exec('PRAGMA optimize');
        return ['expired_daily_rows'=>$days,'expired_hours'=>$hours,'expired_samples'=>$expiredSamples,'expired_packs'=>$expiredPacks,'vacuumed'=>$vacuum,'indexes_changed'=>$indexChanged,
            'db_bytes'=>(int)$pdo->query('PRAGMA page_count')->fetchColumn()*(int)$pdo->query('PRAGMA page_size')->fetchColumn()];
    }

    /**
     * VACUUM INTO can write a compact copy using approximately live pages,
     * rather than requiring twice the old file's size. Only replace a verified
     * checkpoint, and skip when the runner cannot safely fit the copy.
     */
    public static function repack(string $file):array
    {
        if(!is_file($file))throw new RuntimeException('Checkpoint missing');
        $pdo=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $pages=(int)$pdo->query('PRAGMA page_count')->fetchColumn();
        $free=(int)$pdo->query('PRAGMA freelist_count')->fetchColumn();
        $size=(int)$pdo->query('PRAGMA page_size')->fetchColumn();
        $live=($pages-$free)*$size;
        $disk=disk_free_space(dirname($file));
        if($pages===0||$free/$pages<0.10||$disk===false||$disk<$live*1.2+1024*1024*1024)
            return ['repacked'=>false,'live_bytes'=>$live,'free_pages'=>$free,'disk_free'=>$disk];
        $tmp=$file.'.repack-'.bin2hex(random_bytes(6));
        try{
            $before=$pdo->query("SELECT value FROM meta WHERE key='checkpoint_generation'")->fetchColumn();
            $pdo->exec('VACUUM INTO '.$pdo->quote($tmp));
            $pdo=null;
            $verify=new PDO('sqlite:'.$tmp,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            if($verify->query('PRAGMA quick_check')->fetchColumn()!=='ok'||$verify->query("SELECT value FROM meta WHERE key='checkpoint_generation'")->fetchColumn()!==$before)
                throw new RuntimeException('Repacked checkpoint failed verification');
            $verify=null;
            if(!rename($tmp,$file))throw new RuntimeException('Cannot replace checkpoint atomically');
            clearstatcache(true,$file);
            return ['repacked'=>true,'db_bytes'=>filesize($file),'previous_bytes'=>$pages*$size];
        }finally{if(is_file($tmp))unlink($tmp);}
    }

    public function meta(string $key, string $default = ''): string
    {
        $s = $this->pdo->prepare('SELECT value FROM meta WHERE key=?');
        $s->execute([$key]);
        $value = $s->fetchColumn();
        return $value === false ? $default : (string) $value;
    }

    public function setMeta(string $key, string $value): void
    {
        $s = $this->pdo->prepare('INSERT INTO meta VALUES (?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value');
        $s->execute([$key, $value]);
    }

    public function suppress(array $ids): void
    {
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare('INSERT OR IGNORE INTO suppressed VALUES (?)');
            $delete = $this->pdo->prepare('DELETE FROM actors WHERE id=?');
            foreach ($ids as $id) {
                if (!is_int($id) || $id <= 0) {
                    throw new RuntimeException('Opt-out IDs must be positive integers');
                }
                $insert->execute([$id]);
                if($insert->rowCount()>0){
                    DailyPack::excludeAccount($this->pdo,$id);
                    // Hash samples do not retain actor IDs. Invalidate them
                    // when a newly suppressed account cannot be removed alone.
                    $this->pdo->exec('DELETE FROM archive_samples');
                }
                $delete->execute([$id]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function actorStatement(): \PDOStatement
    {
        return $this->pdo->prepare(<<<'SQL'
INSERT INTO actors(id,login,bot,seen_at,discovery)
SELECT :id,:login,:bot,:seen,:source WHERE NOT EXISTS (SELECT 1 FROM suppressed WHERE id=:id)
ON CONFLICT(id) DO UPDATE SET
    login=CASE WHEN actors.profile_at IS NULL AND excluded.seen_at >= actors.seen_at THEN excluded.login ELSE actors.login END,
    seen_at=MAX(actors.seen_at,excluded.seen_at),
    bot=MAX(actors.bot,excluded.bot)
SQL);
    }
}
