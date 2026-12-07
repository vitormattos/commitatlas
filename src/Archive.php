<?php
declare(strict_types=1);

namespace CommitAtlas;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class Archive
{
    public const OPENDIGGER_START = '2026-09-06T00:00:00Z';
    private const FORMAT = 'Y-m-d\TH:00:00\Z';

    public function __construct(private readonly Database $db, private readonly Http $http) {}

    public function hasHour(string $hour): bool
    {
        $s = $this->db->pdo->prepare('SELECT 1 FROM hours WHERE hour=?');
        $s->execute([$hour]);
        return (bool) $s->fetchColumn();
    }

    public function pendingHours(DateTimeImmutable $latest, int $limit, int $days = 365, ?int $now = null, ?DateTimeImmutable $floor = null): array
    {
        if ($limit <= 0 || $days <= 0) {
            return [];
        }
        $latest=$latest->setTimezone(new DateTimeZone('UTC'));
        $latest=$latest->setTime((int)$latest->format('G'),0);
        $floor ??= $latest->modify('-'.($days*24-1).' hours');
        $stmt = $this->db->pdo->prepare('SELECT hour FROM hours WHERE hour BETWEEN ? AND ? UNION SELECT hour FROM archive_failures WHERE hour BETWEEN ? AND ? AND next_attempt > ?');
        $stmt->execute([$floor->format(self::FORMAT),$latest->format(self::FORMAT),$floor->format(self::FORMAT),$latest->format(self::FORMAT),$now ?? time()]);
        $skip = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN),true);
        $pending = [];
        for ($date=$latest; $date >= $floor && count($pending)<$limit; $date=$date->modify('-1 hour')) {
            $hour=$date->format(self::FORMAT);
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

    public static function sourceFor(string $hour): string
    {
        $choice=getenv('ARCHIVE_SOURCE') ?: 'auto';
        if(!in_array($choice,['auto','opendigger','gharchive'],true)){
            throw new RuntimeException('Unknown archive source');
        }
        return $choice!=='gharchive' && $hour>=self::OPENDIGGER_START ? 'opendigger':'gharchive';
    }

    /** Choose current and historical work independently. One large mirror file must not starve older hours. */
    public function targets(DateTimeImmutable $latest,int $historical,int $mirror): array
    {
        $floor=(new DateTimeImmutable('today UTC'))->modify('-365 days');
        $boundary=new DateTimeImmutable(self::OPENDIGGER_START);
        if(self::sourceFor($latest->format(self::FORMAT))==='gharchive'){
            return $this->pendingHours($latest,$historical,365,null,$floor);
        }
        $recentFloor=max($boundary,$floor,$latest->modify('-23 hours'));
        $recent=$this->pendingHours($latest,(int)ceil($mirror/2),365,null,$recentFloor);
        $past=$this->pendingHours($recentFloor->modify('-1 hour'),max(0,$mirror-count($recent)),365,null,max($boundary,$floor));
        $recent=array_merge($recent,$past);
        if(count($recent)<$mirror){
            $all=$this->pendingHours($latest,$mirror,365,null,max($boundary,$floor));
            $recent=array_slice(array_values(array_unique(array_merge($recent,$all))),0,$mirror);
        }
        $old=$this->pendingHours($boundary->modify('-1 hour'),$historical,365,null,$floor);
        $targets=[];
        // Interleave both time ranges: at least one old hour is serviced even if mirror downloads are expensive.
        for($i=0;$i<max(count($recent),count($old));++$i){
            if(isset($recent[$i]))$targets[]=$recent[$i];
            if(isset($old[$i]))$targets[]=$old[$i];
        }
        return $targets;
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
            $source=self::sourceFor($hour);
            $manifest=$this->fetch($hour,$source,$file);
            return $this->ingest($hour,$source,$file,$manifest);
        } finally {
            unlink($file);
        }
    }

    public function fetch(string $hour,string $source,string $file): ?array
    {
        if(!in_array($source,['gharchive','opendigger'],true))throw new RuntimeException('Invalid archive source');
        $date=new DateTimeImmutable($hour,new DateTimeZone('UTC'));
        $name=$date->format('Y-m-d-G');
        $base=$source==='opendigger'?'https://gharchive.open-digger.net/':'https://data.gharchive.org/';
        $manifest=null;
        if($source==='opendigger'){
            $r=$this->http->request($base.$name.'.manifest.json');
            if($r['status']!==200)throw new RuntimeException('Archive manifest HTTP '.$r['status']);
            $manifest=json_decode($r['body'],true,512,JSON_THROW_ON_ERROR);
            if(!self::validManifest($manifest,$date)){
                throw new RuntimeException('Invalid archive manifest');
            }
        }
        $r=$this->http->request($base.$name.'.json.gz',null,$file);
        if($r['status']!==200)throw new RuntimeException('Archive HTTP '.$r['status']);
        return $manifest;
    }

    public static function validManifest(mixed $manifest,DateTimeImmutable $date): bool
    {
        return is_array($manifest)
            && in_array($manifest['hour_utc']??null,[$date->format('Y-m-d-H'),$date->format('Y-m-d-G')],true)
            && is_int($manifest['compressed_bytes']??null)
            && $manifest['compressed_bytes']>0 && $manifest['compressed_bytes']<=2_000_000_000
            && is_int($manifest['event_count']??null) && $manifest['event_count']>0
            && is_string($manifest['sha256']??null) && preg_match('/^[a-f0-9]{64}$/D',$manifest['sha256'])===1;
    }

    public static function fastJsonEnabled():bool
    {
        return getenv('ATLAS_NATIVE_JSON')!=='1' && function_exists('simdjson_decode') && phpversion('simdjson')==='4.0.0';
    }

    public static function decodeEvent(string $line,bool $fast):mixed
    {
        if($fast){
            try{return simdjson_decode($line,true,512);}
            catch(\Throwable $e){
                // The native decoder is authoritative for unsupported inputs,
                // and still rejects malformed JSON with its usual exception.
            }
        }
        return json_decode($line,true,512,JSON_THROW_ON_ERROR);
    }

    public function ingest(string $hour,string $source,string $file,?array $manifest=null,bool $legacy=false): int
    {
        if ($this->hasHour($hour)) {
            return 0;
        }
        $this->db->syncRolling();
        $bytes=filesize($file);
        $sha=hash_file('sha256',$file);
        if($manifest!==null){
            if($bytes!==$manifest['compressed_bytes'] || !hash_equals($manifest['sha256'],$sha)){
                throw new RuntimeException('Archive checksum or size differs from manifest');
            }
        }else{
            // The original archive has no independent manifest. Check gzip CRC and EOF.
            exec('gzip -t -- '.escapeshellarg($file).' 2>/dev/null',$unused,$code);
            if($code!==0)throw new RuntimeException('Invalid or truncated gzip');
        }
        $stream=gzopen($file,'rb');
        if($stream===false)throw new RuntimeException('Cannot read archive');
        $pdo=$this->db->pdo;
        $pdo->exec('DROP TABLE IF EXISTS temp.stage');
        // Normal files fit a bounded in-memory SQLite staging table on
        // the runner. Keep disk staging for unusually large inputs.
        $inMemory=($manifest!==null?$manifest['event_count']<=750000&&$bytes<=400000000:$bytes<=80000000) && getenv('ATLAS_DISK_STAGE')!=='1';
        if($inMemory)$pdo->exec('PRAGMA temp_store=MEMORY');
        // Keep deduplication and aggregation on disk, not a huge PHP associative array.
        $pdo->exec('CREATE TEMP TABLE stage (
            fingerprint BLOB PRIMARY KEY, id INTEGER NOT NULL, login TEXT NOT NULL,
            created TEXT NOT NULL, day TEXT NOT NULL, bot INTEGER NOT NULL,
            push INTEGER NOT NULL, pr INTEGER NOT NULL, issue INTEGER NOT NULL, review INTEGER NOT NULL
        ) WITHOUT ROWID');
        $insert=$pdo->prepare('INSERT OR IGNORE INTO stage VALUES (?,?,?,?,?,?,?,?,?,?)');
        $total=0;$lines=0;$invalid=0;$fastJson=self::fastJsonEnabled();
        $pdo->beginTransaction();
        try{
            while(($line=gzgets($stream))!==false){
                ++$lines;
                $event=self::decodeEvent($line,$fastJson);
                $id=(int)($event['actor']['id']??0);
                $login=$event['actor']['login']??'';
                $type=$event['type']??'';
                $created=$event['created_at']??'';
                if($id<=0 || !is_string($login) || !preg_match('/^[A-Za-z0-9_-]+(?:\[bot\])?$/D',$login)
                    || !is_string($created) || !preg_match('/^\d{4}-\d{2}-\d{2}T/',$created)){
                    ++$invalid;continue;
                }
                $action=$event['payload']['action']??'';
                $eventId=$event['id']??null;
                // Composite event identity avoids known historical ID collisions; fall back to the record itself.
                $fingerprint=hash('xxh128',!$legacy && is_scalar($eventId)?implode('|',[$eventId,$id,$type,$created,$action]):$line,true);
                $insert->bindValue(1,$fingerprint,PDO::PARAM_LOB);
                $insert->bindValue(2,$id,PDO::PARAM_INT);
                $insert->bindValue(3,$login);
                $insert->bindValue(4,$created);
                $insert->bindValue(5,substr($created,0,10));
                $insert->bindValue(6,(int)str_ends_with(strtolower($login),'[bot]'),PDO::PARAM_INT);
                $insert->bindValue(7,(int)($type==='PushEvent'),PDO::PARAM_INT);
                $insert->bindValue(8,(int)($type==='PullRequestEvent' && $action==='opened'),PDO::PARAM_INT);
                $insert->bindValue(9,(int)($type==='IssuesEvent' && $action==='opened'),PDO::PARAM_INT);
                $insert->bindValue(10,(int)($type==='PullRequestReviewEvent' && ($action==='submitted'||(!$legacy && $action==='created'))),PDO::PARAM_INT);
                $insert->execute();
                $total+=$insert->rowCount();
            }
            if($manifest!==null && $lines!==$manifest['event_count']){
                throw new RuntimeException('Archive line count differs from manifest');
            }
            if($total===0)throw new RuntimeException('Archive contained no valid events');
            // Deterministic latest login, independently of MAX(bot); stage has an indexable id grouping.
            $actor=$pdo->prepare(<<<'SQL'
INSERT INTO actors(id,login,bot,seen_at,discovery)
SELECT s.id,s.login,s.bot,MAX(s.created),:source FROM stage s
WHERE NOT EXISTS (SELECT 1 FROM suppressed WHERE suppressed.id=s.id)
GROUP BY s.id
ON CONFLICT(id) DO UPDATE SET
login=CASE WHEN actors.profile_at IS NULL AND excluded.seen_at>=actors.seen_at THEN excluded.login ELSE actors.login END,
seen_at=MAX(actors.seen_at,excluded.seen_at),bot=MAX(actors.bot,excluded.bot)
SQL);
            $actor->execute(['source'=>$source]);
            $pdo->exec(<<<'SQL'
INSERT INTO daily(actor_id,day,events,pushes,prs,issues,reviews)
SELECT s.id,s.day,COUNT(*),SUM(s.push),SUM(s.pr),SUM(s.issue),SUM(s.review)
FROM stage s JOIN actors a ON a.id=s.id GROUP BY s.id,s.day
ON CONFLICT(actor_id,day) DO UPDATE SET events=events+excluded.events,
pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews
SQL);
            $rolling=$pdo->prepare(<<<'SQL'
INSERT INTO rolling(actor_id,events,pushes,prs,issues,reviews)
SELECT s.id,COUNT(*),SUM(s.push),SUM(s.pr),SUM(s.issue),SUM(s.review)
FROM stage s JOIN actors a ON a.id=s.id WHERE s.day>=? AND s.day<? GROUP BY s.id
ON CONFLICT(actor_id) DO UPDATE SET events=events+excluded.events,
pushes=pushes+excluded.pushes,prs=prs+excluded.prs,issues=issues+excluded.issues,reviews=reviews+excluded.reviews
SQL);
            $rolling->execute([$this->db->meta('rolling_start'),$this->db->meta('rolling_end')]);
            $pdo->prepare('INSERT INTO hours VALUES (?,?,?,?,?)')->execute([$hour,$source,$total,$bytes,$sha]);
            if(!$legacy){
                $sample=$pdo->prepare('INSERT INTO archive_samples VALUES (?,?)');
                $sample->bindValue(1,$hour);$sample->bindValue(2,ArchiveQuality::sample($pdo),PDO::PARAM_LOB);$sample->execute();
            }
            if(!$legacy)$pdo->prepare('INSERT INTO review_hours VALUES (?)')->execute([$hour]);
            $pdo->prepare('DELETE FROM archive_failures WHERE hour=?')->execute([$hour]);
            $pdo->prepare('INSERT INTO archive_stats VALUES (?,?,?,?) ON CONFLICT(hour) DO UPDATE SET raw_lines=excluded.raw_lines,invalid=excluded.invalid,duplicates=excluded.duplicates')->execute([$hour,$lines,$invalid,$lines-$invalid-$total]);
            $pdo->commit();
            return $total;
        }catch(\Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }finally{
            gzclose($stream);
            unset($insert);
            $pdo->exec('DROP TABLE IF EXISTS temp.stage');
            if($inMemory)$pdo->exec('PRAGMA temp_store=FILE');
        }
    }
}
