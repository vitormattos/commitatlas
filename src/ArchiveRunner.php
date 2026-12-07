<?php
declare(strict_types=1);
namespace CommitAtlas;

use RuntimeException;

final class ArchiveRunner
{
    public static function run(Database $db,Archive $archive,array $targets,int $seconds): array
    {
        $deadline=time()+$seconds;
        $started=microtime(true);
        $done=0;$failed=0;$skipped=0;$stopReason=null;$sources=[];
        $dbFile=$db->pdo->query('PRAGMA database_list')->fetch()['file']??'';
        $workDir=$dbFile!==''?dirname($dbFile):sys_get_temp_dir();
        $minFree=5*1024*1024*1024;
        foreach($targets as $hour){
            if(!is_string($hour)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:00:00Z$/D',$hour))throw new RuntimeException('Invalid planned hour');
            if(time()>=$deadline){$stopReason='time_budget';break;}
            // Two workers can be downloading at once. Leave space for their
            // temporary archives, SQLite transactions and the final merge.
            foreach(array_unique([$workDir,sys_get_temp_dir()]) as $dir){
                $free=disk_free_space($dir);
                if($free===false||$free<$minFree){
                    $stopReason='disk_reserve';
                    break 2;
                }
            }
            if($archive->hasHour($hour)){++$skipped;continue;}
            $t=microtime(true);
            try{
                $n=$archive->download($hour);
                ++$done;
                $source=Archive::sourceFor($hour);
                $sources[$source]??=['hours'=>0,'seconds'=>0.0];
                ++$sources[$source]['hours'];$sources[$source]['seconds']+=microtime(true)-$t;
                echo "$hour: $n observed events from ".Archive::sourceFor($hour)." in ".round(microtime(true)-$t,2)."s\n";
            }catch(\Throwable $e){
                ++$failed;
                $archive->deferHour($hour);
                fwrite(STDERR,"$hour: ".$e->getMessage()."\n");
            }
        }
        $result=['hours'=>$done,'failed'=>$failed,'skipped'=>$skipped,'elapsed_seconds'=>round(microtime(true)-$started,2),'stop_reason'=>$stopReason,'sources'=>$sources,'json_decoder'=>Archive::fastJsonEnabled()?'simdjson-4.0.0':'native'];
        $db->setMeta('last_collect',json_encode($result,JSON_THROW_ON_ERROR));
        return $result;
    }

    public static function partition(array $targets,int $workers,array $costs=[]): array
    {
        $groups=array_fill(0,$workers,[]);
        if($costs){
            $loads=array_fill(0,$workers,0.0);
            foreach(array_unique($targets) as $hour){
                $worker=array_search(min($loads),$loads,true);
                $groups[$worker][]=$hour;
                $loads[$worker]+=max(1.0,(float)($costs[Archive::sourceFor($hour)]??10));
            }
            return array_values(array_filter($groups));
        }
        // Round-robin each source independently to distribute the larger OpenDigger files.
        $offsets=[];
        foreach(array_unique($targets) as $hour){
            $source=Archive::sourceFor($hour);
            $i=$offsets[$source]??0;
            $groups[$i%$workers][]=$hour;
            $offsets[$source]=$i+1;
        }
        return array_values(array_filter($groups));
    }

    public static function parallel(Database $base,string $path,array $targets,int $seconds,int $workers,array $costs=[]): array
    {
        $free=disk_free_space(dirname($path));
        // A third process is useful only when the runner can accommodate
        // concurrent large compressed downloads and SQLite staging files.
        if($workers>2&&($free===false||$free<16*1024*1024*1024))$workers=2;
        $groups=self::partition($targets,$workers,$costs);
        if(count($groups)<=1){
            $db=Delta::create($base,$path,$targets);
            return self::run($db,new Archive($db,new Http()),$targets,$seconds);
        }
        $started=microtime(true);
        $result=Delta::create($base,$path,[]);
        $dir=dirname($path).'/.archive-workers-'.bin2hex(random_bytes(5));
        if(!mkdir($dir,0700,true))throw new RuntimeException('Cannot create archive worker directory');
        $jobs=[];
        try{
            foreach($groups as $i=>$group){
                $dbPath=$dir.'/'.$i.'.sqlite';
                $plan=$dir.'/'.$i.'.json';
                $delta=Delta::create($base,$dbPath,$group);
                unset($delta);
                file_put_contents($plan,json_encode($group,JSON_THROW_ON_ERROR));
                $env=getenv();
                $env['ATLAS_DB']=$dbPath;
                $proc=proc_open([PHP_BINARY,'-d','memory_limit=384M',dirname(__DIR__).'/bin/atlas.php','collect-hours',$plan,(string)$seconds],
                    [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR],$pipes,null,$env);
                if(!is_resource($proc))throw new RuntimeException('Cannot start archive worker');
                $jobs[]=['proc'=>$proc,'db'=>$dbPath];
            }
            $failed=0;$done=0;$workerErrors=0;$stopReasons=[];$sources=[];
            foreach($jobs as &$job){
                $exit=proc_close($job['proc']);
                $job['proc']=null;
                if($exit!==0)++$workerErrors;
                // A worker can still have successful transactional checkpoints after a nonzero exit.
                $child=new Database($job['db']);
                $summary=json_decode($child->meta('last_collect','{}'),true);
                unset($child);
                $merged=Delta::merge($result,$job['db']);
                $done+=$merged['merged_hours'];
                $failed+=(int)($summary['failed']??0);
                if(isset($summary['stop_reason']))$stopReasons[]=$summary['stop_reason'];
                foreach($summary['sources']??[] as $source=>$stats){
                    $sources[$source]??=['hours'=>0,'seconds'=>0.0];
                    $sources[$source]['hours']+=(int)$stats['hours'];
                    $sources[$source]['seconds']+=(float)$stats['seconds'];
                }
            }
            unset($job);
            $summary=['hours'=>$done,'failed'=>$failed,'worker_errors'=>$workerErrors,'workers'=>count($jobs),'stop_reasons'=>$stopReasons,'sources'=>$sources,'json_decoder'=>Archive::fastJsonEnabled()?'simdjson-4.0.0':'native','elapsed_seconds'=>round(microtime(true)-$started,2)];
            $result->setMeta('last_collect',json_encode($summary,JSON_THROW_ON_ERROR));
            return $summary;
        }finally{
            foreach($jobs as $job){
                if(is_resource($job['proc'])){proc_terminate($job['proc']);proc_close($job['proc']);}
            }
            foreach(glob($dir.'/*')?:[] as $file)unlink($file);
            rmdir($dir);
        }
    }
}
