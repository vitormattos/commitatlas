<?php
declare(strict_types=1);

namespace CommitAtlas;

use RuntimeException;

final class GitHub
{
    public function __construct(private readonly Database $db, private readonly GitHubApi $http) {}

    public function discover(int $pages): int
    {
        $total = 0;
        for ($i = 0; $i < $pages; ++$i) {
            $cursor = (int) $this->db->meta('users_since', '0');
            $users = $this->http->github('users?per_page=100&since=' . $cursor);
            if ($users === []) {
                break;
            }
            $this->db->pdo->beginTransaction();
            try {
                $stmt = $this->db->actorStatement();
                foreach ($users as $user) {
                    $id = (int) ($user['id'] ?? 0);
                    if ($id <= $cursor) {
                        continue;
                    }
                    $cursor = $id;
                    // Do not confuse organizations with individual accounts. Bots remain visible.
                    if (!in_array($user['type'] ?? '', ['User','Bot'], true)) {
                        continue;
                    }
                    $stmt->execute(['id'=>$id,'login'=>$user['login'],'bot'=>(int) (($user['type'] ?? '') === 'Bot' || str_ends_with($user['login'],'[bot]')),
                        'seen'=>'1970-01-01T00:00:00Z','source'=>'github-users']);
                    ++$total;
                }
                $this->db->setMeta('users_since', (string) $cursor);
                $this->db->pdo->commit();
            } catch (\Throwable $e) {
                $this->db->pdo->rollBack();
                throw $e;
            }
        }
        return $total;
    }

    public function refresh(int $limit, int $seconds = 240): array
    {
        $deadline = time() + $seconds;
        // Reserve capacity both for new/active accounts and for the oldest outstanding work.
        $limit = max(0, $limit);
        if ($limit === 0) {
            return ['attempted'=>0,'updated'=>0,'deferred'=>0];
        }
        $pdo = $this->db->pdo;
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time()-7*86400);
        $condition = 'next_attempt <= ' . time() . ' AND (metrics_at IS NULL OR metrics_at < ' . $pdo->quote($cutoff) . ')';
        $select = 'SELECT id,login,bot,failures FROM actors WHERE '.$condition;
        // Preserve capacity for previously measured accounts, even while discovery outpaces enrichment.
        $recent = $pdo->query($select.' AND metrics_at IS NULL ORDER BY seen_at DESC,id LIMIT '.(int)ceil($limit*0.4))->fetchAll();
        $stale = $pdo->query($select.' AND metrics_at IS NOT NULL ORDER BY metrics_at,id LIMIT '.(int)ceil($limit*0.3))->fetchAll();
        $old = $pdo->query($select." ORDER BY COALESCE(metrics_at,''),id LIMIT ".$limit)->fetchAll();
        $rows = [];
        foreach (array_merge($recent,$stale,$old) as $row) {
            $rows[$row['id']] = $row;
            if (count($rows) >= $limit) {
                break;
            }
        }
        $end = new \DateTimeImmutable('today UTC');
        $start = $end->modify('-365 days')->format('Y-m-d\TH:i:s\Z');
        $end = $end->modify('-1 second')->format('Y-m-d\TH:i:s\Z');
        $stats = ['attempted'=>0,'updated'=>0,'deferred'=>0];
        foreach (array_chunk($rows, 12) as $batch) {
            if (time() >= $deadline) {
                break;
            }
            $this->batch($batch, $start, $end, $stats, $deadline);
        }
        return $stats;
    }

    private function batch(array $rows, string $start, string $end, array &$stats, int $deadline): void
    {
        if (!$rows || time() >= $deadline) {
            return;
        }
        $fields = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $login = json_encode($row['login'], JSON_THROW_ON_ERROR);
            $fields[] = 'u'.$id.':user(login:'.$login.'){databaseId login location contributionsCollection(from:"'.$start.'",to:"'.$end.'"){totalCommitContributions restrictedContributionsCount contributionCalendar{totalContributions}}}';
        }
        try {
            $result = $this->http->github('graphql', ['query'=>'query{rateLimit{remaining resetAt} '.implode(' ', $fields).'}']);
        } catch (RuntimeException $e) {
            // Authentication, rate limits and outages are global errors; keep all prior data.
            if (preg_match('/HTTP (401|403|429)/', $e->getMessage())) {
                throw $e;
            }
            if (count($rows) > 1 && time() < $deadline) {
                $mid = intdiv(count($rows),2);
                $this->batch(array_slice($rows,0,$mid),$start,$end,$stats,$deadline);
                $this->batch(array_slice($rows,$mid),$start,$end,$stats,$deadline);
                return;
            }
            foreach ($rows as $row) {
                $this->defer($row);
                ++$stats['attempted'];
                ++$stats['deferred'];
            }
            return;
        }
        foreach ($result['errors'] ?? [] as $error) {
            if (in_array($error['type'] ?? '', ['RATE_LIMITED','FORBIDDEN'], true) && empty($error['path'])) {
                throw new RuntimeException('GraphQL global limit or permission error');
            }
        }
        $data = $result['data'] ?? [];
        $failed = [];
        foreach ($rows as $row) {
            $u = $data['u'.$row['id']] ?? null;
            $c = $u['contributionsCollection'] ?? null;
            if (is_array($u) && (int) ($u['databaseId'] ?? 0) === (int) $row['id']
                && $this->validCounts($c)) {
                $this->save($row, $u, $c, $start, $end);
                ++$stats['attempted'];
                ++$stats['updated'];
            } else {
                $failed[] = $row;
            }
        }
        if (isset($data['rateLimit']['remaining']) && $data['rateLimit']['remaining'] < 5) {
            throw new RuntimeException('GraphQL budget exhausted; checkpoint retained');
        }
        if ($failed && count($rows) > 1 && time() < $deadline) {
            // Only retry failed aliases, not the successful users or the entire country.
            if (count($failed) === count($rows)) {
                $mid = intdiv(count($failed), 2);
                $this->batch(array_slice($failed,0,$mid),$start,$end,$stats,$deadline);
                $this->batch(array_slice($failed,$mid),$start,$end,$stats,$deadline);
            } else {
                $this->batch($failed,$start,$end,$stats,$deadline);
            }
        } else {
            foreach ($failed as $row) {
                if (time() >= $deadline) {
                    return;
                }
                // A rename or a costly contribution field must not silently delete an account.
                if (count($rows) === 1 && $this->single($row,$start,$end)) {
                    ++$stats['updated'];
                } else {
                    $this->defer($row);
                    ++$stats['deferred'];
                }
                ++$stats['attempted'];
            }
        }
    }

    private function validCounts(mixed $c): bool
    {
        return is_array($c) && is_int($c['totalCommitContributions'] ?? null)
            && is_int($c['restrictedContributionsCount'] ?? null)
            && is_int($c['contributionCalendar']['totalContributions'] ?? null)
            && $c['restrictedContributionsCount'] <= $c['contributionCalendar']['totalContributions'];
    }

    private function single(array $row, string $start, string $end): bool
    {
        // Resolve renamed accounts by immutable ID, then fetch expensive metrics separately.
        try {
            $u = $this->http->github('user/' . (int) $row['id']);
            if ((int) ($u['id'] ?? 0) !== (int) $row['id'] || !isset($u['login'])) {
                return false;
            }
            $stmt = $this->db->pdo->prepare('UPDATE actors SET login=?,country=?,profile_at=?,bot=MAX(bot,?) WHERE id=?');
            $stmt->execute([$u['login'],Country::resolve($u['location'] ?? null),gmdate('Y-m-d\TH:i:s\Z'),
                (int) (($u['type'] ?? '') === 'Bot'),$row['id']]);
            $login = json_encode($u['login'], JSON_THROW_ON_ERROR);
            $prefix = 'query{user(login:'.$login.'){databaseId contributionsCollection(from:"'.$start.'",to:"'.$end.'"){';
            $counts = [];
            foreach (['totalCommitContributions','restrictedContributionsCount','contributionCalendar{totalContributions}'] as $field) {
                $r = $this->http->github('graphql',['query'=>$prefix.$field.'}}}']);
                $result = $r['data']['user'] ?? null;
                if ((int) ($result['databaseId'] ?? 0) !== (int) $row['id'] || !is_array($result['contributionsCollection'] ?? null)) {
                    return false;
                }
                $counts += $result['contributionsCollection'];
            }
            if (!$this->validCounts($counts)) {
                return false;
            }
            $this->save($row,$u,$counts,$start,$end);
            return true;
        } catch (\Throwable $e) {
            if (preg_match('/HTTP (401|403|429)/', $e->getMessage())) {
                throw $e;
            }
            return false;
        }
    }

    private function defer(array $row): void
    {
        $failures = min(20,(int) $row['failures']+1);
        $stmt = $this->db->pdo->prepare('UPDATE actors SET failures=?,next_attempt=?,status=? WHERE id=?');
        $stmt->execute([$failures,time()+min(604800,300*(2**min(11,$failures))), 'retry', $row['id']]);
    }

    private function save(array $row,array $user,array $counts,string $start,string $end): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $commits = $counts['totalCommitContributions'];
        $all = $counts['contributionCalendar']['totalContributions'];
        $public = $all - $counts['restrictedContributionsCount'];
        $pdo = $this->db->pdo;
        $pdo->beginTransaction();
        try {
            $s = $pdo->prepare('UPDATE actors SET login=?,country=?,profile_at=?,metrics_at=?,next_attempt=0,failures=0,commits=?,contributions=?,all_contributions=?,status=?,window_start=?,window_end=? WHERE id=?');
            $s->execute([$user['login'],Country::resolve($user['location'] ?? null),$now,$now,$commits,$public,$all,'ok',$start,$end,$row['id']]);
            $s = $pdo->prepare('INSERT INTO snapshots VALUES (?,?,?,?,?,?,?) ON CONFLICT(actor_id,day) DO UPDATE SET commits=excluded.commits,contributions=excluded.contributions,all_contributions=excluded.all_contributions,window_start=excluded.window_start,window_end=excluded.window_end');
            $s->execute([$row['id'],substr($now,0,10),$commits,$public,$all,$start,$end]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
