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
