<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use CommitAtlas\{Archive,ArchiveRunner,BulkImport,CycleBudget,DailyPack,Database,Delta,Exporter,GitHub,Http,MetricsDelta,Publication,Reconcile,Recovery,ReviewRepair};

date_default_timezone_set('UTC');
$root = dirname(__DIR__);
$db = new Database(getenv('ATLAS_DB') ?: $root . '/state/atlas.sqlite');
$db->suppress(json_decode(file_get_contents($root . '/config/opt-out.json'), true, 512, JSON_THROW_ON_ERROR));
$http = new Http(getenv('GITHUB_TOKEN') ?: '');
$archive = new Archive($db, $http);
$github = new GitHub($db,$http);
$command = $argv[1] ?? 'help';

try {
    switch ($command) {
        case 'collect':
        case 'collect-delta':
            $deltaPath=$command==='collect-delta'?($argv[2]??throw new RuntimeException('Delta path required')):null;
            if($deltaPath!==null)array_splice($argv,2,1);
            $max=max(0,(int)($argv[2]??24));
            $seconds=max(1,(int)($argv[3]??600));
            $mirror=max(0,(int)($argv[4]??1));
            $workers=max(1,min(3,(int)($argv[5]??1)));
            $adaptive=getenv('ATLAS_ADAPTIVE_ARCHIVE')==='1' && $deltaPath!==null;
            $latest=(new DateTimeImmutable('now UTC'))->modify('-3 hours')->setTime((int)gmdate('G',time()-10800),0);
            if($adaptive){
                $last=json_decode($db->meta('last_archive_full','{}'),true)?:[];
                $pending=['gharchive'=>0,'opendigger'=>0];
                foreach($archive->targets($latest,8760,8760) as $hour)++$pending[Archive::sourceFor($hour)];
                $budget=CycleBudget::archive($last,$pending,$workers);
                $max=$budget['historical'];$mirror=$budget['mirror'];$seconds=$budget['seconds'];
                echo json_encode(['archive_budget'=>$budget],JSON_THROW_ON_ERROR)."\n";
            }
            $targets=$archive->targets($latest,$max,$mirror);
            if($deltaPath!==null){
                $summary=ArchiveRunner::parallel($db,$deltaPath,$targets,$seconds,$workers,$budget['cost_seconds']??[]);
                if(getenv('ATLAS_PACK_DELTA')==='1'){
                    $out=new Database($deltaPath);
                    $summary['packed_daily']=DailyPack::pack($out,120,12000000,null,true);
                    $out->setMeta('last_collect',json_encode($summary,JSON_THROW_ON_ERROR));
                    unset($out);
                }
                if($adaptive){
                    $summary['historical_budget']=$max;$summary['mirror_budget']=$mirror;
                    $out=new Database($deltaPath);
                    $out->setMeta('last_archive_full',json_encode($summary,JSON_THROW_ON_ERROR));
                    unset($out);
                }
                if(getenv('ATLAS_PACK_DELTA')==='1')$summary['delta_repack']=Database::repack($deltaPath);
            }else{
                $summary=ArchiveRunner::run($db,$archive,$targets,$seconds);
            }
            echo json_encode($summary,JSON_THROW_ON_ERROR)."\n";
            if($targets && $summary['hours']===0 && $summary['failed']>0)exit(2);
            break;
        case 'collect-hours':
            $targets=json_decode(file_get_contents($argv[2]??''),true,512,JSON_THROW_ON_ERROR);
            if(!is_array($targets)||!array_is_list($targets))throw new RuntimeException('Invalid archive plan');
            echo json_encode(ArchiveRunner::run($db,$archive,$targets,max(1,(int)($argv[3]??600))),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'prepare-review-repair':
            echo json_encode(ReviewRepair::prepare($db,$argv[2]??throw new RuntimeException('Repair directory required'),max(1,min(3,(int)($argv[3]??2)))),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'apply-review-repair':
            $n=0;
            foreach(glob(($argv[2]??''). '/*.json')?:[] as $file){
                try{$n+=ReviewRepair::apply($db,json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR));}
                catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");}
            }
            echo json_encode(['reviews_added'=>$n],JSON_THROW_ON_ERROR)."\n";
            break;
        case 'prepare-repair':
            echo json_encode(Reconcile::prepare($db,$argv[2]??throw new RuntimeException('Repair directory required')),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'apply-repair':
            echo json_encode(Reconcile::apply($db,$argv[2]??throw new RuntimeException('Repair directory required')),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'plan':
            echo json_encode(Delta::plan($db,$argv[2]??throw new RuntimeException('Plan path required')),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'merge-delta':
            echo json_encode(Delta::merge($db,$argv[2]??throw new RuntimeException('Delta path required')),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'import-users':
            echo json_encode((new BulkImport($db))->users($argv[2]??'', $argv[3]??'bulk'),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'discover':
            echo 'Discovered: '.$github->discover(max(0,(int) ($argv[2] ?? 5)),max(1,(int)($argv[3]??120)))."\n";
            break;
        case 'profiles':
            echo json_encode($github->profiles(max(0,(int)($argv[2]??2000)),max(1,(int)($argv[3]??90))),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'refresh':
            echo json_encode($github->refresh(max(0,(int) ($argv[2] ?? 240)),max(1,(int) ($argv[3] ?? 240))),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'api-cycle':
            echo json_encode(CycleBudget::runApi($db,getenv('GITHUB_TOKEN')?:'',($argv[2]??'smoke')==='full'),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'publication-fingerprint':
            echo Publication::fingerprint($db,$argv[2]??'local')."\n";
            break;
        case 'stamp-delta':
        case 'verify-delta':
            $method=$command==='stamp-delta'?'stamp':'verify';
            Recovery::$method($argv[2]??'', $argv[3]??'', $argv[4]??'');
            break;
        case 'api-plan':
            echo json_encode(MetricsDelta::plan($db,$argv[2]??throw new RuntimeException('API plan path required')),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'api-seal':
            echo json_encode(MetricsDelta::seal($db,$argv[2]??throw new RuntimeException('API delta path required')),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'api-merge':
            echo json_encode(MetricsDelta::merge($db,$argv[2]??throw new RuntimeException('API delta path required')),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'repack':
            $file=$db->pdo->query('PRAGMA database_list')->fetch()['file'];
            unset($archive,$github,$db);
            echo json_encode(Database::repack($file),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'pack-daily':
            $db->syncRolling();
            echo json_encode(DailyPack::pack($db,max(1,(int)($argv[2]??120)),max(1,(int)($argv[3]??8000000))),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'compact':
            $result=$db->compact();
            $db->setMeta('checkpoint_generation',bin2hex(random_bytes(16)));
            echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
            break;
        case 'export':
            $manifest = (new Exporter($db,getenv('ATLAS_EXPORT_PLAIN')!=='1'))->write($argv[2] ?? $root.'/state/public');
            echo json_encode($manifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
            break;
        case 'help':
            echo "Usage: php bin/atlas.php collect [historical hours] [seconds] [mirror hours] | collect-delta [file] [hours] [seconds] [mirror hours] | merge-delta [file] | import-users [ndjson] [source] | discover [pages] [seconds] | refresh [accounts] [seconds] | export [directory]\n";
            break;
        default:
            throw new RuntimeException('Unknown command');
    }
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage()."\n");
    exit(1);
}
