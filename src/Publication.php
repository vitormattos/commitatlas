<?php
declare(strict_types=1);
namespace CommitAtlas;

/** Exact deterministic fingerprint of user-visible data, not of queue telemetry. */
final class Publication
{
    public static function fingerprint(Database $db,string $revision,?int $now=null):string
    {
        $now??=time();
        $db->syncRolling(gmdate('Y-m-d',$now-365*86400),gmdate('Y-m-d',$now));
        $pdo=$db->pdo;
        $hash=hash_init('sha256');
        $add=static function(mixed $row)use($hash):void{
            hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
        };
        $floor=$db->meta('rolling_start').'T00:00:00Z';
        $add(json_decode($db->meta('geo_estimates','{}'),true)?:[]);
        $add(['publication-v1',$revision,gmdate('Y-m-d',$now),$floor,$db->meta('users_since','0')]);
        // Include sampled and unknown counts, status, location, login and
        // complete rolling metrics in stable immutable-ID order.
        $stmt=$pdo->query('SELECT a.id,a.login,a.country,a.bot,a.profile_at,a.metrics_at,a.status,a.window_start,a.window_end,
            a.commits,a.contributions,a.all_contributions,
            COALESCE(r.events,0),COALESCE(r.pushes,0),COALESCE(r.prs,0),COALESCE(r.issues,0),COALESCE(r.reviews,0)
            FROM actors a LEFT JOIN rolling r ON r.actor_id=a.id ORDER BY a.id');
        while($row=$stmt->fetch(\PDO::FETCH_NUM))$add($row);
        $stmt->closeCursor();
        // The public coverage file and quality indicators are also part of
        // the semantic version. Timing/error diagnostics are intentionally
        // not considered changes to a ranking.
        $stmt=$pdo->prepare('SELECT h.*,s.raw_lines,s.invalid,s.duplicates,r.original_sha256,r.original_events,r.original_bytes,r.mirror_sha256,r.mirror_events,r.mirror_bytes,r.reconciled_at,
            EXISTS(SELECT 1 FROM review_hours v WHERE v.hour=h.hour)
            FROM hours h LEFT JOIN archive_stats s ON s.hour=h.hour LEFT JOIN archive_reconciliations r ON r.hour=h.hour
            WHERE h.hour>=? ORDER BY h.hour');
        $stmt->execute([$floor]);
        while($row=$stmt->fetch(\PDO::FETCH_NUM))$add($row);
        $stmt->closeCursor();
        $stmt=$pdo->prepare('SELECT COUNT(*) FROM archive_failures WHERE hour>=?');$stmt->execute([$floor]);$add((int)$stmt->fetchColumn());
        $add((int)$pdo->query('SELECT COUNT(*) FROM metric_parts')->fetchColumn());
        $add((int)$pdo->query('SELECT COUNT(*) FROM archive_samples')->fetchColumn());
        $stmt=$pdo->prepare('SELECT COUNT(*) FROM actors WHERE metrics_at IS NOT NULL AND commits IS NOT NULL AND COALESCE(window_end,metrics_at)>=?');
        $stmt->execute([gmdate('Y-m-d\TH:i:s\Z',$now-7*86400)]);$add((int)$stmt->fetchColumn());
        return hash_final($hash);
    }
}
