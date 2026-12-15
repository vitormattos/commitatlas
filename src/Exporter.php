<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

final class Exporter
{
    public const PAGE_SIZE = 200;
    public const CHUNK_SIZE = 1000;
    public const PROFILE_CHUNK_SIZE = 4096;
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
            FROM actors a LEFT JOIN rolling d ON d.actor_id=a.id ORDER BY a.login COLLATE NOCASE,a.id');
        $accounts=(int)$pdo->query('SELECT COUNT(*) FROM ranking')->fetchColumn();
        $floor=$pdo->quote($start.'T00:00:00Z');
        $ceiling=$pdo->quote($this->db->meta('rolling_end').'T00:00:00Z');
        $audit=ArchiveQuality::audit($this->db,$start.'T00:00:00Z',$this->db->meta('rolling_end').'T00:00:00Z');
        $manifest=[
            'schema'=>9,'profile_encoding'=>'ordered-columns-v1','profile_chunk_size'=>self::PROFILE_CHUNK_SIZE,'profile_id_encoding'=>'u32-or-array','rank_encoding'=>'hybrid-profile-refs-v1','rank_reference_max_blocks'=>RankCodec::MAX_PROFILE_BLOCKS,'profile_defaults'=>ProfileCodec::DEFAULTS,'version_block_size'=>AssetVersions::BLOCK_SIZE,'zero_masks'=>self::SHARED_ZEROS,'compression'=>$this->compress?'gzip':'none','gzip_level'=>$this->compress?$this->gzipLevel:null,
            'publication_fingerprint'=>getenv('ATLAS_PUBLICATION_FINGERPRINT')?:null,
            'publication_revision'=>getenv('GITHUB_SHA')?:null,
            'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'page_size'=>self::PAGE_SIZE,'chunk_size'=>self::CHUNK_SIZE,
            'window_start'=>$start,'window_end'=>$this->db->meta('rolling_end'),'window_end_exclusive'=>true,'accounts'=>$accounts,
            'metrics_known'=>(int)$pdo->query('SELECT COUNT(commits) FROM ranking')->fetchColumn(),
            'refresh_policy_days'=>['recent_observed_activity'=>7,'nonzero_without_observed_activity'=>30,'zero_without_observed_activity'=>90],
            'metrics_fresh'=>(int)$pdo->query('SELECT COUNT(*) FROM ranking WHERE COALESCE(window_end,metrics_at)>='.$pdo->quote(gmdate('Y-m-d\TH:i:s\Z',time()-7*86400)))->fetchColumn(),
            'profiles_checked'=>(int)$pdo->query('SELECT COUNT(profile_at) FROM actors')->fetchColumn(),
            'countries_resolved'=>(int)$pdo->query("SELECT COUNT(*) FROM ranking WHERE country!='ZZ'")->fetchColumn(),
            'rest_cursor'=>(int)$this->db->meta('users_since','0'),
            'geo_estimates'=>array_map(static fn($e)=>['candidates'=>(int)$e['candidates'],'checked_at'=>gmdate('Y-m-d\\TH:i:s\\Z',(int)$e['checked_at']),'terms'=>(int)$e['terms']],json_decode($this->db->meta('geo_estimates','{}'),true)?:[]),
            'archive'=>$pdo->query('SELECT source,COUNT(*) AS hours,SUM(events) AS events,MIN(hour) AS first_hour,MAX(hour) AS last_hour FROM hours WHERE hour>='.$floor.' AND hour<'.$ceiling.' GROUP BY source ORDER BY source')->fetchAll(),
            'archive_failures'=>(int)$pdo->query('SELECT COUNT(*) FROM archive_failures WHERE hour>='.$floor)->fetchColumn(),
            'archive_target_hours'=>365*24,
            'current_day_hours'=>(int)$pdo->query('SELECT COUNT(*) FROM hours WHERE hour>='.$ceiling)->fetchColumn(),
            'archive_quality'=>[
                'historical_source_gap_possible'=>true,
                'legacy_hours_after_mirror_start'=>(int)$pdo->query("SELECT COUNT(*) FROM hours WHERE source='gharchive' AND hour>=".$pdo->quote(Archive::OPENDIGGER_START))->fetchColumn(),
                'reconciled_hours'=>(int)$pdo->query('SELECT COUNT(*) FROM archive_reconciliations')->fetchColumn(),
                'review_hours_corrected'=>(int)$pdo->query('SELECT COUNT(*) FROM review_hours WHERE hour>='.$floor)->fetchColumn(),
                'review_hours_pending'=>(int)$pdo->query('SELECT COUNT(*) FROM hours h WHERE h.hour>='.$floor.' AND NOT EXISTS (SELECT 1 FROM review_hours r WHERE r.hour=h.hour)')->fetchColumn(),
                'raw_archives_retained'=>false,
                ...$audit['summary'],
                'cross_hour_deduplication'=>false,
                'metrics_are_github_contribution_samples'=>true,
            ],'metrics'=>self::METRICS,'regions'=>[],
            'partial_samples'=>(int)$pdo->query('SELECT COUNT(*) FROM metric_parts')->fetchColumn(),
            'last_api_cycle'=>json_decode($this->db->meta('last_api_cycle','null'),true),
            'last_archive_full'=>json_decode($this->db->meta('last_archive_full','null'),true),
            'last_api_merge'=>json_decode($this->db->meta('last_api_merge','null'),true),
            'last_profiles'=>json_decode($this->db->meta('last_profiles','null'),true),
            'last_geo'=>json_decode($this->db->meta('last_geo','null'),true),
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
        // Freshness is a property of the dated official sample, not a
        // second measure of historical activity. Only measured rows are read.
        $age7=$pdo->quote(gmdate('Y-m-d\\TH:i:s\\Z',time()-7*86400));
        $age30=$pdo->quote(gmdate('Y-m-d\\TH:i:s\\Z',time()-30*86400));
        $age90=$pdo->quote(gmdate('Y-m-d\\TH:i:s\\Z',time()-90*86400));
        $sample='COALESCE(window_end,metrics_at)';
        $freshness=['known'=>0,'within_7_days'=>0,'due'=>0];
        foreach($manifest['regions'] as &$region)$region['freshness']=$freshness;
        unset($region);
        $sql="SELECT country,COUNT(*) AS known,
            SUM($sample>=$age7) AS within_7_days,
            SUM($sample<$age7 AND (seen_at>$sample OR (COALESCE(all_contributions,0)>0 AND $sample<$age30) OR $sample<$age90)) AS due
            FROM actors WHERE metrics_at IS NOT NULL AND commits IS NOT NULL GROUP BY country";
        foreach($pdo->query($sql) as $row){
            $counts=[];
            foreach(array_keys($freshness) as $key){
                $counts[$key]=(int)$row[$key];
                $freshness[$key]+=$counts[$key];
            }
            $manifest['regions'][$row['country']]['freshness']=$counts;
        }
        $manifest['regions']['world']['freshness']=$freshness;
        $manifest['metrics_fresh']=$freshness['within_7_days'];
        // If unknown-location accounts dominate a stream, materializing that
        // almost-identical region twice wastes both storage and sorting time.
        // Use sparse per-chunk prefix counts over the already sorted global data.
        $unknown=(int)$pdo->query("SELECT COUNT(*) FROM ranking WHERE country='ZZ'")->fetchColumn();
        $reuseZeros=$unknown>=1000 && $unknown*2>=$accounts;


        $referenceChunks=0;$referenceRows=0;$ties=[];$sharedRows=0;
        // Sort once per metric; use an indexed view for dense unknown-region streams.
        foreach(self::METRICS as $metric=>$name){
            $buffers=[];$pages=[];$counts=[];
            foreach($regions as $region=>$label){$buffers[$region]=[];$pages[$region]=0;$counts[$region]=0;}
            $where=isset(self::SHARED_ZEROS[$metric])?"$metric>0":"$metric IS NOT NULL";
            $density=$pdo->query("SELECT COUNT(*) AS n,COALESCE(SUM(country='ZZ'),0) AS unknown FROM ranking WHERE $where")->fetch();
            $reuseZZ=isset($regions['ZZ']) && (int)$density['unknown']>=1000 && 2*(int)$density['unknown']>=(int)$density['n'];
            // Common low scores form alphabetically ordered, dense suffixes.
            // Reuse the canonical profiles rather than storing their names
            // or ordinals again. Each nonempty tier averages at least
            // PROFILE_CHUNK_SIZE/128 matching rows per profile block.
            $cutoff=0;
            if(isset(self::SHARED_ZEROS[$metric])&&$accounts>=10000){
                $min=max(1000,(int)ceil($accounts/128));
                foreach($pdo->query("SELECT $metric AS value,COUNT(*) AS n,SUM(country='ZZ') AS zz FROM ranking WHERE $metric BETWEEN 1 AND 64 GROUP BY $metric ORDER BY $metric") as $v){
                    if((int)$v['value']!==$cutoff+1||(int)$v['n']<$min||($reuseZZ&&(int)$v['zz']<$min))break;
                    ++$cutoff;
                }
                if($cutoff){
                    $ties['world'][$metric]=$cutoff;
                    if($reuseZZ)$ties['ZZ'][$metric]=$cutoff;
                }
            }
            $index=[];$prefixCount=0;
            $flush=function(string $region)use($dir,$metric,$reuseZZ,&$index,&$prefixCount,&$buffers,&$pages,&$referenceChunks,&$referenceRows):void{
                if(!$buffers[$region])return;
                $chunk=++$pages[$region];
                if($region==='world'&&$reuseZZ){
                    $n=0;
                    foreach($buffers[$region] as $row)if($row[1]==='ZZ')++$n;
                    if($n){$prefixCount+=$n;$index[]=[$chunk,$prefixCount];}
                }
                $rows=$buffers[$region];
                $encoded=RankCodec::encode($rows,self::PROFILE_CHUNK_SIZE);
                if(isset($encoded['r'])){++$referenceChunks;$referenceRows+=count($rows);}
                $this->json("$dir/rank/$region/$metric/$chunk.json",$encoded);
                $buffers[$region]=[];
            };
            $scan=$where;
            if($cutoff&&$reuseZZ)$scan.=" AND ($metric>$cutoff OR country!='ZZ')";
            $stmt=$pdo->query("SELECT login,country,$metric AS value,bot,metrics_at,status,rowid-1 AS ordinal FROM ranking WHERE $scan ORDER BY $metric DESC,rowid");
            while($row=$stmt->fetch()){
                $record=[$row['login'],$row['country'],(int)$row['value'],(bool)$row['bot'],$row['metrics_at'],$row['status'],(int)$row['ordinal']];
                foreach(['world',$row['country']] as $region){
                    if(isset($ties[$region][$metric])&&(int)$row['value']<=$cutoff)continue;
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
        $this->writeProfilesAndZeros($dir,$pdo,$regions,$manifest,$reuseZeros,$ties);
        foreach($ties as $region=>$metrics)foreach($metrics as $metric=>$cutoff)
            $sharedRows+=$manifest['regions'][$region]['metrics'][$metric]['positive_count']-$manifest['regions'][$region]['metrics'][$metric]['materialized_count'];
        $manifest['rank_references']=['chunks'=>$referenceChunks,'rows'=>$referenceRows,'shared_tie_rows'=>$sharedRows];
        $manifest['asset_versions']=$this->versions->catalogs(fn(string $path,array $values):string=>$this->json("$dir/$path",$values));
        // The manifest and coverage remain ordinary JSON and document every source/checksum.
         $coverage=$pdo->query('SELECT h.*,s.raw_lines,s.invalid,s.duplicates,r.original_sha256,r.original_events,r.original_bytes,r.mirror_sha256,r.mirror_events,r.mirror_bytes,r.reconciled_at FROM hours h LEFT JOIN archive_stats s ON s.hour=h.hour LEFT JOIN archive_reconciliations r ON r.hour=h.hour WHERE h.hour>='.$floor.' AND h.hour<'.$ceiling.' ORDER BY h.hour')->fetchAll();
        foreach($coverage as &$hour)$hour+=($audit['details'][$hour['hour']]??[]);
        unset($hour);
        $this->json("$dir/coverage.json",$coverage,false);
        $manifest['export']=['files'=>$this->files+1,'payload_bytes'=>$this->bytes,'elapsed_seconds'=>round(microtime(true)-$started,2)];
        $this->json("$dir/manifest.json",$manifest,false);
        return $manifest;
    }
    private function writeProfilesAndZeros(string $dir,\PDO $pdo,array $regions,array &$manifest,bool $reuseZZ,array $ties=[]):void
    {
        $buffers=[];$chunks=[];$totals=[];$index=[];
        foreach($regions as $region=>$label){
            $buffers[$region]=[];$chunks[$region]=0;
            $totals[$region]=array_fill_keys(array_keys(self::SHARED_ZEROS),0);
            $index[$region]=array_fill_keys(array_keys(self::SHARED_ZEROS),[]);
        }
        $profile=[];$boundaries=[];$tieIndex=[];$tieTotals=[];
        $countZeros=static function(array $rows,bool $unknownOnly=false):array{
            $counts=array_fill_keys(array_keys(self::SHARED_ZEROS),0);
            foreach($rows as $row){
                if($unknownOnly&&$row['country']!=='ZZ')continue;
                foreach(self::SHARED_ZEROS as $metric=>$bit)if((int)$row[$metric]===0)++$counts[$metric];
            }
            return $counts;
        };
        $recordCounts=static function(string $region,int $chunk,array $counts)use(&$index,&$totals):void{
            foreach($counts as $metric=>$n){
                if($n){$totals[$region][$metric]+=$n;$index[$region][$metric][]=[$chunk,$totals[$region][$metric]];}
            }
        };
        $flushProfiles=function()use($dir,$reuseZZ,&$profile,&$boundaries,&$chunks,$countZeros,$recordCounts,$ties,&$tieIndex,&$tieTotals):void{
            if(!$profile)return;
            $chunk=++$chunks['world'];
            $this->json("$dir/rank/world/profiles/$chunk.json",ProfileCodec::encode($profile));
            $boundaries[]=strtolower($profile[count($profile)-1]['login']);
            $recordCounts('world',$chunk,$countZeros($profile));
            if($reuseZZ)$recordCounts('ZZ',$chunk,$countZeros($profile,true));
            foreach($ties as $region=>$metrics){
                $counts=[];
                foreach($profile as $row){
                    if($region==='ZZ'&&$row['country']!=='ZZ')continue;
                    foreach($metrics as $metric=>$limit){
                        $value=(int)$row[$metric];
                        if($value>0&&$value<=$limit)$counts[$metric][$value]=($counts[$metric][$value]??0)+1;
                    }
                }
                foreach($counts as $metric=>$values)foreach($values as $value=>$n){
                    $total=$tieTotals[$region][$metric][$value]=($tieTotals[$region][$metric][$value]??0)+$n;
                    $tieIndex[$region][$metric][$value][]=[$chunk,$total];
                }
            }
            $profile=[];
        };
        $flushRegion=function(string $region)use($dir,&$buffers,&$chunks,$recordCounts):void{
            if(!$buffers[$region])return;
            $chunk=++$chunks[$region];
            $counts=array_fill_keys(array_keys(self::SHARED_ZEROS),0);
            foreach($buffers[$region] as $row)
                foreach(self::SHARED_ZEROS as $metric=>$bit)if(($row[5]&$bit)!==0)++$counts[$metric];
            $recordCounts($region,$chunk,$counts);
            $this->json("$dir/rank/$region/zero/$chunk.json",$buffers[$region]);
            $buffers[$region]=[];
        };
        // One ordered, complete identity/profile stream doubles as the
        // alphabetic zero tail of the global and dense unknown-region rankings.
        // Sparse regional zero tails are intentionally materialized: a country
        // page must not fetch hundreds of global chunks for 200 rows.
        $stmt=$pdo->query('SELECT * FROM ranking ORDER BY rowid');
        while($row=$stmt->fetch()){
            $profile[]=$row;
            if(count($profile)===self::PROFILE_CHUNK_SIZE)$flushProfiles();
            $region=$row['country'];
            if($reuseZZ&&$region==='ZZ')continue;
            $mask=0;
            foreach(self::SHARED_ZEROS as $metric=>$bit)if((int)$row[$metric]===0)$mask|=$bit;
            if(!$mask)continue;
            $buffers[$region][]=[$row['login'],$region,(bool)$row['bot'],$row['metrics_at'],$row['status'],$mask];
            if(count($buffers[$region])===self::CHUNK_SIZE)$flushRegion($region);
        }
        $flushProfiles();
        $this->json("$dir/rank/world/profile-index.json",$boundaries);
        $manifest['profile_chunks']=count($boundaries);
        foreach($ties as $region=>$metrics)foreach($metrics as $metric=>$cutoff){
            $info=&$manifest['regions'][$region]['metrics'][$metric];
            $info['materialized_count']=$info['positive_count'];$info['shared_values']=[];
            for($value=$cutoff;$value>=1;--$value){
                $total=$tieTotals[$region][$metric][$value]??0;
                if(!$total)throw new RuntimeException('Empty selected shared tie');
                $info['shared_values'][]=[$value,$total];
                $info['positive_count']+=$total;$info['count']+=$total;
                $this->json("$dir/rank/$region/".$metric."_ties/$value.json",$tieIndex[$region][$metric][$value]);
                unset($tieIndex[$region][$metric][$value]);
            }
            $info['pages']=(int)ceil($info['count']/self::PAGE_SIZE);
            unset($info,$tieIndex[$region][$metric]);
        }
        foreach($regions as $region=>$label){
            if($region!=='world')$flushRegion($region);
            $shared=$region==='world'||($reuseZZ&&$region==='ZZ');
            if($chunks[$region]>0||$shared)$this->json("$dir/rank/$region/zero-index.json",$index[$region]);
            foreach(self::SHARED_ZEROS as $metric=>$bit){
                $info=&$manifest['regions'][$region]['metrics'][$metric];
                $info['zero_count']=$totals[$region][$metric];
                if($shared)$info['zero_from_profiles']=true;
                $info['count']+=$info['zero_count'];
                $info['pages']=(int)ceil($info['count']/self::PAGE_SIZE);
                unset($info);
            }
        }
    }
}
