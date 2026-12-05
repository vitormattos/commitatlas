<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use CommitAtlas\{Archive,BulkImport,Database,Delta,Exporter,GitHub,Http};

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
            $max = max(0,(int) ($argv[2] ?? 24));
            $deadline=time()+max(1,(int)($argv[3]??600));
            $mirror=max(0,(int)($argv[4]??1));
            $latest = (new DateTimeImmutable('now UTC'))->modify('-3 hours')->setTime((int) gmdate('G',time()-10800),0);
            $targets = $archive->targets($latest,$max,$mirror);
            if($deltaPath!==null){
                $db=Delta::create($db,$deltaPath,$targets);
                $archive=new Archive($db,$http);
            }
            $errors=0;$done=0;$started=microtime(true);
            foreach ($targets as $hour) {
                if(time()>=$deadline)break;
                $t=microtime(true);
                try {
                    $n=$archive->download($hour);
                    ++$done;
                    echo "$hour: $n observed events from ".$archive->sourceFor($hour)." in ".round(microtime(true)-$t,2)."s\n";
                } catch (Throwable $e) {
                    ++$errors;
                    $archive->deferHour($hour);
                    fwrite(STDERR, "$hour: ".$e->getMessage()."\n");
                }
            }
            $summary=['hours'=>$done,'failed'=>$errors,'elapsed_seconds'=>round(microtime(true)-$started,2)];
            $db->setMeta('last_collect',json_encode($summary,JSON_THROW_ON_ERROR));
            echo json_encode($summary,JSON_THROW_ON_ERROR)."\n";
            if($targets && $done===0 && $errors>0)exit(2);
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
        case 'refresh':
            echo json_encode($github->refresh(max(0,(int) ($argv[2] ?? 240)),max(1,(int) ($argv[3] ?? 240))),JSON_THROW_ON_ERROR)."\n";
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
