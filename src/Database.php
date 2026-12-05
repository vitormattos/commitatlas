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
CREATE INDEX IF NOT EXISTS actors_measured_age ON actors(metrics_at) WHERE metrics_at IS NOT NULL;
CREATE TABLE IF NOT EXISTS archive_stats (
    hour TEXT PRIMARY KEY REFERENCES hours(hour) ON DELETE CASCADE,
    raw_lines INTEGER NOT NULL, invalid INTEGER NOT NULL, duplicates INTEGER NOT NULL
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

    public function syncRolling(?string $start=null): void
    {
        $start ??= gmdate('Y-m-d',time()-365*86400);
        $previous=$this->meta('rolling_start','');
        if($previous===$start)return;
        $this->pdo->beginTransaction();
        try{
            if($previous==='' || $previous>$start){
                $this->pdo->exec('DELETE FROM rolling');
                $stmt=$this->pdo->prepare('INSERT INTO rolling(actor_id,events,pushes,prs,issues,reviews) SELECT actor_id,SUM(events),SUM(pushes),SUM(prs),SUM(issues),SUM(reviews) FROM daily WHERE day>=? GROUP BY actor_id');
                $stmt->execute([$start]);
            }else{
                // Only expired dates are scanned; compact() later discards them.
                $stmt=$this->pdo->prepare('WITH expired AS (SELECT actor_id,SUM(events) AS events,SUM(pushes) AS pushes,SUM(prs) AS prs,SUM(issues) AS issues,SUM(reviews) AS reviews FROM daily WHERE day>=? AND day<? GROUP BY actor_id) UPDATE rolling SET events=rolling.events-expired.events,pushes=rolling.pushes-expired.pushes,prs=rolling.prs-expired.prs,issues=rolling.issues-expired.issues,reviews=rolling.reviews-expired.reviews FROM expired WHERE expired.actor_id=rolling.actor_id');
                $stmt->execute([$previous,$start]);
                $this->pdo->exec('DELETE FROM rolling WHERE events=0');
            }
            $this->setMeta('rolling_start',$start);
            $this->pdo->commit();
        }catch(\Throwable $e){
            $this->pdo->rollBack();
            throw $e;
        }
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
            'actors_measured_age'=>'CREATE INDEX actors_measured_age ON actors(metrics_at) WHERE metrics_at IS NOT NULL',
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
            $stmt=$pdo->prepare('DELETE FROM hours WHERE hour<?');$stmt->execute([$floor]);$hours=$stmt->rowCount();
            $stmt=$pdo->prepare('DELETE FROM archive_failures WHERE hour<?');$stmt->execute([$floor]);
            $stmt=$pdo->prepare('DELETE FROM metric_parts WHERE window_end<?');
            $stmt->execute([gmdate('Y-m-d\\TH:i:s\\Z',time()-7*86400)]);
            $pdo->exec('DROP TABLE IF EXISTS snapshots');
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
        if($vacuum)$pdo->exec('VACUUM');
        $pdo->exec('PRAGMA optimize');
        return ['expired_daily_rows'=>$days,'expired_hours'=>$hours,'vacuumed'=>$vacuum,'indexes_changed'=>$indexChanged,
            'db_bytes'=>(int)$pdo->query('PRAGMA page_count')->fetchColumn()*(int)$pdo->query('PRAGMA page_size')->fetchColumn()];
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
