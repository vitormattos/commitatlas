<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

final class Exporter
{
    public const PAGE_SIZE = 200;
    public const CHUNK_SIZE = 1000;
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
    // Store identical zero-valued rows once per region.
    private const SHARED_ZEROS=['pushes'=>1,'prs'=>2,'issues'=>4,'reviews'=>8,'events'=>16];
    private int $files=0;
    private int $bytes=0;
    private AssetVersions $versions;
    private string $outputRoot;
    private int $gzipLevel=6;

    public function __construct(private readonly Database $db,private readonly bool $compress=true) {}

    private function json(string $file,array $data,bool $compress=true): string
    {
        $payload=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $digest=AssetVersions::digest($payload);
        $this->versions->add(substr($file,strlen($this->outputRoot)+1),$digest);
        if($compress && $this->compress){
            $file.='.gz';
            $payload=gzencode($payload,$this->gzipLevel);
            if($payload===false)throw new RuntimeException('Compression failed');
        }
        if(!is_dir(dirname($file)) && !mkdir(dirname($file),0775,true) && !is_dir(dirname($file))){
            throw new RuntimeException('Cannot create export directory');
        }
        $written=file_put_contents($file,$payload);
        if($written!==strlen($payload))throw new RuntimeException('Export write failed');
        ++$this->files;
        $this->bytes+=$written;
        return $digest;
    }

    public function write(string $dir): array
    {
        if(file_exists($dir))throw new RuntimeException('Export directory must not exist: '.$dir);
        if(!mkdir($dir,0775,true))throw new RuntimeException('Cannot create export directory');
        $this->files=0;$this->bytes=0;
        $this->versions=new AssetVersions();
        $requested=getenv('ATLAS_GZIP_LEVEL');
        $this->gzipLevel=$requested===false?6:max(3,min(9,(int)$requested));
        $this->outputRoot=rtrim($dir,'/');
        $dir=$this->outputRoot;
        $started=microtime(true);
        $pdo=$this->db->pdo;
        $this->db->syncRolling();
        $start=$this->db->meta('rolling_start');
        $pdo->exec('DROP TABLE IF EXISTS temp.ranking');
        $pdo->exec('CREATE TEMP TABLE ranking AS SELECT a.id,a.login,a.country,a.bot,a.metrics_at,a.window_start,a.window_end,a.status,a.commits,a.contributions,a.all_contributions,
            COALESCE(d.events,0) AS events,COALESCE(d.pushes,0) AS pushes,COALESCE(d.prs,0) AS prs,COALESCE(d.issues,0) AS issues,COALESCE(d.reviews,0) AS reviews
            FROM actors a LEFT JOIN rolling d ON d.actor_id=a.id');
        $accounts=(int)$pdo->query('SELECT COUNT(*) FROM ranking')->fetchColumn();
        $prefix=$accounts<500000?2:($accounts<8000000?3:4);
        $floor=$pdo->quote($start.'T00:00:00Z');
        $manifest=[
            'schema'=>6,'profile_encoding'=>'sparse-columns-v1','profile_defaults'=>ProfileCodec::DEFAULTS,'version_block_size'=>AssetVersions::BLOCK_SIZE,'zero_masks'=>self::SHARED_ZEROS,'compression'=>$this->compress?'gzip':'none','gzip_level'=>$this->compress?$this->gzipLevel:null,'profile_prefix'=>$prefix,
            'publication_fingerprint'=>getenv('ATLAS_PUBLICATION_FINGERPRINT')?:null,
            'publication_revision'=>getenv('GITHUB_SHA')?:null,
            'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'page_size'=>self::PAGE_SIZE,'chunk_size'=>self::CHUNK_SIZE,
            'window_start'=>$start,'accounts'=>$accounts,
            'metrics_known'=>(int)$pdo->query('SELECT COUNT(commits) FROM ranking')->fetchColumn(),
            'refresh_policy_days'=>['recent_observed_activity'=>7,'nonzero_without_observed_activity'=>30,'zero_without_observed_activity'=>90],
            'metrics_fresh'=>(int)$pdo->query('SELECT COUNT(*) FROM ranking WHERE COALESCE(window_end,metrics_at)>='.$pdo->quote(gmdate('Y-m-d\TH:i:s\Z',time()-7*86400)))->fetchColumn(),
            'profiles_checked'=>(int)$pdo->query('SELECT COUNT(profile_at) FROM actors')->fetchColumn(),
            'countries_resolved'=>(int)$pdo->query("SELECT COUNT(*) FROM ranking WHERE country!='ZZ'")->fetchColumn(),
            'rest_cursor'=>(int)$this->db->meta('users_since','0'),
            'archive'=>$pdo->query('SELECT source,COUNT(*) AS hours,SUM(events) AS events,MIN(hour) AS first_hour,MAX(hour) AS last_hour FROM hours WHERE hour>='.$floor.' GROUP BY source ORDER BY source')->fetchAll(),
            'archive_failures'=>(int)$pdo->query('SELECT COUNT(*) FROM archive_failures WHERE hour>='.$floor)->fetchColumn(),
            'archive_target_hours'=>365*24,
            'archive_quality'=>[
                'historical_source_gap_possible'=>true,
                'legacy_hours_after_mirror_start'=>(int)$pdo->query("SELECT COUNT(*) FROM hours WHERE source='gharchive' AND hour>=".$pdo->quote(Archive::OPENDIGGER_START))->fetchColumn(),
                'reconciled_hours'=>(int)$pdo->query('SELECT COUNT(*) FROM archive_reconciliations')->fetchColumn(),
                'review_hours_corrected'=>(int)$pdo->query('SELECT COUNT(*) FROM review_hours WHERE hour>='.$floor)->fetchColumn(),
                'review_hours_pending'=>(int)$pdo->query('SELECT COUNT(*) FROM hours h WHERE h.hour>='.$floor.' AND NOT EXISTS (SELECT 1 FROM review_hours r WHERE r.hour=h.hour)')->fetchColumn(),
                'raw_archives_retained'=>false,
                'cross_hour_deduplication'=>false,
                'metrics_are_github_contribution_samples'=>true,
            ],'metrics'=>self::METRICS,'regions'=>[],
            'partial_samples'=>(int)$pdo->query('SELECT COUNT(*) FROM metric_parts')->fetchColumn(),
            'last_api_cycle'=>json_decode($this->db->meta('last_api_cycle','null'),true),
            'last_archive_full'=>json_decode($this->db->meta('last_archive_full','null'),true),
            'last_api_merge'=>json_decode($this->db->meta('last_api_merge','null'),true),
            'last_profiles'=>json_decode($this->db->meta('last_profiles','null'),true),
            'last_discover'=>json_decode($this->db->meta('last_discover','null'),true),
            'last_refresh'=>json_decode($this->db->meta('last_refresh','null'),true),
            'last_collect'=>json_decode($this->db->meta('last_collect','null'),true),
        ];
        $regions=['world'=>'Worldwide (discovered accounts)'];
        foreach($pdo->query('SELECT DISTINCT country FROM ranking ORDER BY country') as $row){
            $code=$row['country'];
            $regions[$code]=$code==='ZZ'?'Unknown / unresolved location':Country::name($code);
        }
        foreach($regions as $region=>$label)$manifest['regions'][$region]=['name'=>$label,'metrics'=>[]];
        // If unknown-location accounts dominate a stream, materializing that
        // almost-identical region twice wastes both storage and sorting time.
        // Use sparse per-chunk prefix counts over the already sorted global data.
        $unknown=(int)$pdo->query("SELECT COUNT(*) FROM ranking WHERE country='ZZ'")->fetchColumn();
        $reuseZeros=$unknown>=1000 && $unknown*2>=$accounts;


        // Sort once per metric; use an indexed view for dense unknown-region streams.
        foreach(self::METRICS as $metric=>$name){
            $buffers=[];$pages=[];$counts=[];
            foreach($regions as $region=>$label){$buffers[$region]=[];$pages[$region]=0;$counts[$region]=0;}
            $where=isset(self::SHARED_ZEROS[$metric])?"$metric>0":"$metric IS NOT NULL";
            $density=$pdo->query("SELECT COUNT(*) AS n,COALESCE(SUM(country='ZZ'),0) AS unknown FROM ranking WHERE $where")->fetch();
            $reuseZZ=isset($regions['ZZ']) && (int)$density['unknown']>=1000 && 2*(int)$density['unknown']>=(int)$density['n'];
            $index=[];$prefixCount=0;
            $flush=function(string $region)use($dir,$metric,$reuseZZ,&$index,&$prefixCount,&$buffers,&$pages):void{
                if(!$buffers[$region])return;
                $chunk=++$pages[$region];
                if($region==='world'&&$reuseZZ){
                    $n=0;
                    foreach($buffers[$region] as $row)if($row[1]==='ZZ')++$n;
                    if($n){$prefixCount+=$n;$index[]=[$chunk,$prefixCount];}
                }
                $this->json("$dir/rank/$region/$metric/$chunk.json",$buffers[$region]);
                $buffers[$region]=[];
            };
            $stmt=$pdo->query("SELECT login,country,$metric AS value,bot,metrics_at,status FROM ranking WHERE $where ORDER BY $metric DESC,login COLLATE NOCASE,id");
            while($row=$stmt->fetch()){
                $record=[$row['login'],$row['country'],(int)$row['value'],(bool)$row['bot'],$row['metrics_at'],$row['status']];
                foreach(['world',$row['country']] as $region){
                    ++$counts[$region];
                    if($reuseZZ&&$region==='ZZ')continue;
                    $buffers[$region][]=$record;
                    if(count($buffers[$region])===self::CHUNK_SIZE)$flush($region);
                }
            }
            foreach($regions as $region=>$label){
                $flush($region);
                $manifest['regions'][$region]['metrics'][$metric]=[
                    'count'=>$counts[$region],'pages'=>(int)ceil($counts[$region]/self::PAGE_SIZE),'chunks'=>$pages[$region],
                    'positive_count'=>$counts[$region],'zero_count'=>0,
                ];
            }
            if($reuseZZ){
                if($prefixCount!==$counts['ZZ'])throw new RuntimeException('Global region index count mismatch');
                $this->json("$dir/rank/ZZ/$metric-index.json",$index);
                $manifest['regions']['ZZ']['metrics'][$metric]['positive_from_world']=true;
                $manifest['regions']['ZZ']['metrics'][$metric]['chunks']=count($index);
            }
        }
        $this->writeSharedZeros($dir,$pdo,$regions,$manifest,$reuseZeros);
        // Grow the number of lookup shards with the index; fetch only one shard per search.
        $pdo->sqliteCreateFunction('login_bucket',static fn(string $login):string=>substr(hash('sha256',strtolower($login)),0,$prefix),1);
        $stmt=$pdo->query('SELECT *,login_bucket(login) AS bucket FROM ranking ORDER BY bucket,login COLLATE NOCASE,id');
        $bucket=null;$records=[];
        while($row=$stmt->fetch()){
            if($bucket!==null && $bucket!==$row['bucket']){
                $this->json("$dir/users/$bucket.json",ProfileCodec::encode($records));
                $records=[];
            }
            $bucket=$row['bucket'];
            unset($row['bucket'],$row['status'],$row['bot']);
            $records[]=$row;
        }
        if($bucket!==null)$this->json("$dir/users/$bucket.json",ProfileCodec::encode($records));
        $manifest['asset_versions']=$this->versions->catalogs(fn(string $path,array $values):string=>$this->json("$dir/$path",$values));
        // The manifest and coverage remain ordinary JSON and document every source/checksum.
        $this->json("$dir/coverage.json",$pdo->query('SELECT h.*,s.raw_lines,s.invalid,s.duplicates,r.original_sha256,r.original_events,r.original_bytes,r.mirror_sha256,r.mirror_events,r.mirror_bytes,r.reconciled_at FROM hours h LEFT JOIN archive_stats s ON s.hour=h.hour LEFT JOIN archive_reconciliations r ON r.hour=h.hour WHERE h.hour>='.$floor.' ORDER BY h.hour')->fetchAll(),false);
        $manifest['export']=['files'=>$this->files+1,'payload_bytes'=>$this->bytes,'elapsed_seconds'=>round(microtime(true)-$started,2)];
        $this->json("$dir/manifest.json",$manifest,false);
        return $manifest;
    }
    private function writeSharedZeros(string $dir,\PDO $pdo,array $regions,array &$manifest,bool $reuseZZ):void
    {
        $buffers=[];$chunks=[];$totals=[];$index=[];
        foreach($regions as $region=>$label){
            $buffers[$region]=[];$chunks[$region]=0;
            $totals[$region]=array_fill_keys(array_keys(self::SHARED_ZEROS),0);
            $index[$region]=array_fill_keys(array_keys(self::SHARED_ZEROS),[]);
        }
        $flush=function(string $region) use($dir,$reuseZZ,&$buffers,&$chunks,&$totals,&$index):void{
            if(!$buffers[$region])return;
            $chunk=++$chunks[$region];
            $counts=array_fill_keys(array_keys(self::SHARED_ZEROS),0);
            $unknown=$counts;
            foreach($buffers[$region] as $row){
                foreach(self::SHARED_ZEROS as $metric=>$bit){
                    if(($row[5]&$bit)===0)continue;
                    ++$counts[$metric];
                    if($region==='world'&&$reuseZZ&&$row[1]==='ZZ')++$unknown[$metric];
                }
            }
            foreach($counts as $metric=>$n){
                if($n){
                    $totals[$region][$metric]+=$n;
                    $index[$region][$metric][]=[$chunk,$totals[$region][$metric]];
                }
                if($unknown[$metric]){
                    $totals['ZZ'][$metric]+=$unknown[$metric];
                    $index['ZZ'][$metric][]=[$chunk,$totals['ZZ'][$metric]];
                }
            }
            $this->json("$dir/rank/$region/zero/$chunk.json",$buffers[$region]);
            $buffers[$region]=[];
        };
        // Exactly the same secondary sort as each ordinary zero-valued tail.
        $stmt=$pdo->query('SELECT login,country,bot,metrics_at,status,pushes,prs,issues,reviews,events FROM ranking
            WHERE pushes=0 OR prs=0 OR issues=0 OR reviews=0 OR events=0 ORDER BY login COLLATE NOCASE,id');
        while($row=$stmt->fetch()){
            $mask=0;
            foreach(self::SHARED_ZEROS as $metric=>$bit)if((int)$row[$metric]===0)$mask|=$bit;
            $record=[$row['login'],$row['country'],(bool)$row['bot'],$row['metrics_at'],$row['status'],$mask];
            foreach(['world',$row['country']] as $region){
                if($reuseZZ&&$region==='ZZ')continue;
                $buffers[$region][]=$record;
                if(count($buffers[$region])===self::CHUNK_SIZE)$flush($region);
            }
        }
        foreach($regions as $region=>$label){
            $flush($region);
            if($chunks[$region]>0||($reuseZZ&&$region==='ZZ'))$this->json("$dir/rank/$region/zero-index.json",$index[$region]);
            foreach(self::SHARED_ZEROS as $metric=>$bit){
                $info=&$manifest['regions'][$region]['metrics'][$metric];
                $info['zero_count']=$totals[$region][$metric];
                if($reuseZZ&&$region==='ZZ')$info['zero_from_world']=true;
                $info['count']+=$info['zero_count'];
                $info['pages']=(int)ceil($info['count']/self::PAGE_SIZE);
                unset($info);
            }
        }
    }

}
