<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

final class Exporter
{
    public const PAGE_SIZE = 200;
    private const METRICS = [
        'commits'=>'GitHub commits',
        'contributions'=>'GitHub public contributions',
        'all_contributions'=>'GitHub visible total contributions',
        'events'=>'Observed public events',
        'pushes'=>'Observed pushes',
        'prs'=>'Observed PRs opened',
        'issues'=>'Observed issues opened',
        'reviews'=>'Observed PR reviews submitted',
    ];

    public function __construct(private readonly Database $db) {}

    private function json(string $file, array $data): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file),0775,true);
        }
        if (file_put_contents($file,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)) === false) {
            throw new RuntimeException('Export write failed');
        }
    }

    public function write(string $dir): array
    {
        if (file_exists($dir)) {
            throw new RuntimeException('Export directory must not exist: '.$dir);
        }
        mkdir($dir,0775,true);
        $pdo=$this->db->pdo;
        $start=gmdate('Y-m-d',time()-365*86400);
        $pdo->exec('DROP TABLE IF EXISTS temp.ranking');
        $pdo->exec('CREATE TEMP TABLE ranking AS SELECT a.id,a.login,a.country,a.bot,a.metrics_at,a.window_start,a.window_end,a.status,a.commits,a.contributions,a.all_contributions,
            COALESCE(d.events,0) AS events,COALESCE(d.pushes,0) AS pushes,COALESCE(d.prs,0) AS prs,COALESCE(d.issues,0) AS issues,COALESCE(d.reviews,0) AS reviews
            FROM actors a LEFT JOIN (SELECT actor_id,SUM(events) events,SUM(pushes) pushes,SUM(prs) prs,SUM(issues) issues,SUM(reviews) reviews FROM daily WHERE day >= '.$pdo->quote($start).' GROUP BY actor_id) d ON d.actor_id=a.id');
        $pdo->exec('CREATE INDEX temp.ranking_country ON ranking(country)');
        $manifest=[
            'schema'=>1,'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'page_size'=>self::PAGE_SIZE,
            'window_start'=>$start,'accounts'=>(int)$pdo->query('SELECT COUNT(*) FROM ranking')->fetchColumn(),
            'metrics_known'=>(int)$pdo->query('SELECT COUNT(commits) FROM ranking')->fetchColumn(),
            'profiles_checked'=>(int)$pdo->query('SELECT COUNT(profile_at) FROM actors')->fetchColumn(),
            'rest_cursor'=>(int)$this->db->meta('users_since','0'),
            'archive'=>$pdo->query('SELECT source,COUNT(*) AS hours,SUM(events) AS events,MIN(hour) AS first_hour,MAX(hour) AS last_hour FROM hours GROUP BY source ORDER BY source')->fetchAll(),
            'archive_target_hours'=>365*24,'metrics'=>self::METRICS,'regions'=>[],
        ];
        $regions=['world'=>'Worldwide (discovered accounts)'];
        foreach ($pdo->query('SELECT DISTINCT country FROM ranking ORDER BY country') as $row) {
            $code=$row['country'];
            $regions[$code]=$code === 'ZZ' ? 'Unknown / unresolved location' : Country::name($code);
        }
        foreach ($regions as $region=>$label) {
            $where=$region==='world' ? '1=1' : 'country='.$pdo->quote($region);
            $manifest['regions'][$region]=['name'=>$label,'metrics'=>[]];
            foreach (self::METRICS as $metric=>$name) {
                $stmt=$pdo->query("SELECT login,country,$metric AS value,bot,metrics_at,status FROM ranking WHERE $where AND $metric IS NOT NULL ORDER BY $metric DESC,login COLLATE NOCASE,id");
                $page=[];$pageNo=0;$count=0;
                while ($row=$stmt->fetch()) {
                    ++$count;
                    $page[]=[(string)$row['login'],$row['country'],(int)$row['value'],(bool)$row['bot'],$row['metrics_at'],$row['status']];
                    if (count($page)===self::PAGE_SIZE) {
                        $this->json("$dir/rank/$region/$metric/".(++$pageNo).'.json',$page);
                        $page=[];
                    }
                }
                if ($page) {
                    $this->json("$dir/rank/$region/$metric/".(++$pageNo).'.json',$page);
                }
                $manifest['regions'][$region]['metrics'][$metric]=['count'=>$count,'pages'=>$pageNo];
            }
        }
        $pdo->sqliteCreateFunction('login_bucket',static fn(string $login): string => substr(hash('sha256',strtolower($login)),0,2),1);
        $stmt=$pdo->query('SELECT *,login_bucket(login) AS bucket FROM ranking ORDER BY bucket,login COLLATE NOCASE,id');
        $bucket=null;$records=[];
        while ($row=$stmt->fetch()) {
            if ($bucket!==null && $bucket!==$row['bucket']) {
                $this->json("$dir/users/$bucket.json",$records);
                $records=[];
            }
            $bucket=$row['bucket'];
            unset($row['bucket']);
            $records[]=$row;
        }
        if ($bucket!==null) {
            $this->json("$dir/users/$bucket.json",$records);
        }
        $this->json("$dir/coverage.json",$pdo->query('SELECT * FROM hours ORDER BY hour')->fetchAll());
        $this->json("$dir/manifest.json",$manifest);
        return $manifest;
    }
}
