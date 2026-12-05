<?php
declare(strict_types=1);

namespace CommitAtlas;

use RuntimeException;

final class Archive
{
    public function __construct(private readonly Database $db, private readonly Http $http) {}

    public function hasHour(string $hour): bool
    {
        $s = $this->db->pdo->prepare('SELECT 1 FROM hours WHERE hour=?');
        $s->execute([$hour]);
        return (bool) $s->fetchColumn();
    }

    public function pendingHours(\DateTimeImmutable $latest, int $limit, int $days = 365, ?int $now = null): array
    {
        if ($limit <= 0 || $days <= 0) {
            return [];
        }
        $latest = $latest->setTimezone(new \DateTimeZone('UTC'))->setTime((int)$latest->setTimezone(new \DateTimeZone('UTC'))->format('G'),0);
        $floor = $latest->modify('-'.($days*24-1).' hours');
        $format = 'Y-m-d\\TH:00:00\\Z';
        $stmt = $this->db->pdo->prepare('SELECT hour FROM hours WHERE hour BETWEEN ? AND ? UNION SELECT hour FROM archive_failures WHERE hour BETWEEN ? AND ? AND next_attempt > ?');
        $stmt->execute([$floor->format($format),$latest->format($format),$floor->format($format),$latest->format($format),$now ?? time()]);
        $skip = array_fill_keys($stmt->fetchAll(\PDO::FETCH_COLUMN),true);
        $pending = [];
        for ($date=$latest; $date >= $floor && count($pending)<$limit; $date=$date->modify('-1 hour')) {
            $hour=$date->format($format);
            if (!isset($skip[$hour])) {
                $pending[]=$hour;
            }
        }
        return $pending;
    }

    public function deferHour(string $hour, ?int $now = null): void
    {
        $stmt=$this->db->pdo->prepare('SELECT failures FROM archive_failures WHERE hour=?');
        $stmt->execute([$hour]);
        $failures=min(20,(int)$stmt->fetchColumn()+1);
        $stmt=$this->db->pdo->prepare('INSERT INTO archive_failures VALUES (?,?,?) ON CONFLICT(hour) DO UPDATE SET failures=excluded.failures,next_attempt=excluded.next_attempt');
        $stmt->execute([$hour,$failures,($now ?? time())+min(86400,300*(2**min(9,$failures)))]);
    }

    public function download(string $hour): int
    {
        if ($this->hasHour($hour)) {
            return 0;
        }
        $file = tempnam(sys_get_temp_dir(), 'atlas-');
        if ($file === false) {
            throw new RuntimeException('Cannot create download');
        }
        try {
            $date = new \DateTimeImmutable($hour, new \DateTimeZone('UTC'));
            $name = $date->format('Y-m-d-G') . '.json.gz';
            $sources = getenv('ARCHIVE_SOURCE') === 'opendigger' && $date->format('Y-m-d') >= '2026-09-06'
                ? ['opendigger'=>'https://gharchive.open-digger.cn/']
                : ['gharchive'=>'https://data.gharchive.org/'];
            $lastError = 'Archive unavailable';
            foreach ($sources as $source => $base) {
                try {
                    $r = $this->http->request($base . $name, null, $file);
                    if ($r['status'] !== 200) {
                        throw new RuntimeException('Archive HTTP ' . $r['status']);
                    }
                    return $this->ingest($hour, $source, $file);
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                }
            }
            throw new RuntimeException($lastError);
        } finally {
            unlink($file);
        }
    }

    public function ingest(string $hour, string $source, string $file): int
    {
        if ($this->hasHour($hour)) {
            return 0;
        }
        // Validate the complete gzip before recording a checkpoint.
        exec('gzip -t -- ' . escapeshellarg($file) . ' 2>/dev/null', $unused, $code);
        if ($code !== 0) {
            throw new RuntimeException('Invalid or truncated gzip');
        }
        $stream = gzopen($file, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Cannot read archive');
        }
        $pdo = $this->db->pdo;
        $actor = $this->db->actorStatement();
        $daily = $pdo->prepare(<<<'SQL'
INSERT INTO daily(actor_id,day,events,pushes,prs,issues,reviews)
SELECT :id,:day,1,:push,:pr,:issue,:review WHERE EXISTS (SELECT 1 FROM actors WHERE id=:id)
ON CONFLICT(actor_id,day) DO UPDATE SET events=events+1,pushes=pushes+excluded.pushes,
prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews
SQL);
        $total = 0;
        $seen = [];
        $pdo->beginTransaction();
        try {
            while (($line = gzgets($stream)) !== false) {
                $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $id = (int) ($event['actor']['id'] ?? 0);
                $login = $event['actor']['login'] ?? '';
                $type = $event['type'] ?? '';
                $created = $event['created_at'] ?? '';
                if ($id <= 0 || !is_string($login) || !preg_match('/^[A-Za-z0-9_-]+(?:\[bot\])?$/D', $login)
                    || !is_string($created) || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $created)) {
                    continue;
                }
                // IDs have collided across event families and years; deduplicate only identical records within a file.
                $key = hash('xxh128', $line);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                ++$total;
                $actor->execute(['id'=>$id,'login'=>$login,'bot'=>(int) str_ends_with(strtolower($login),'[bot]'),'seen'=>$created,'source'=>$source]);
                $action = $event['payload']['action'] ?? '';
                $daily->execute([
                    'id'=>$id,'day'=>substr($created,0,10),'push'=>(int) ($type === 'PushEvent'),
                    'pr'=>(int) ($type === 'PullRequestEvent' && $action === 'opened'),
                    'issue'=>(int) ($type === 'IssuesEvent' && $action === 'opened'),
                    'review'=>(int) ($type === 'PullRequestReviewEvent' && $action === 'submitted'),
                ]);
            }
            if ($total === 0) {
                throw new RuntimeException('Archive contained no valid events');
            }
            $s = $pdo->prepare('INSERT INTO hours VALUES (?,?,?,?,?)');
            $s->execute([$hour,$source,$total,filesize($file),hash_file('sha256',$file)]);
            $pdo->prepare('DELETE FROM archive_failures WHERE hour=?')->execute([$hour]);
            $pdo->commit();
            return $total;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            gzclose($stream);
        }
    }
}
