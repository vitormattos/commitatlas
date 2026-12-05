<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use CommitAtlas\{Archive,Database,Exporter,GitHub,Http};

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
            $max = max(0,(int) ($argv[2] ?? 2));
            $latest = (new DateTimeImmutable('now UTC'))->modify('-3 hours')->setTime((int) gmdate('G',time()-10800),0);
            $floor = $latest->modify('-364 days');
            $targets = [];
            // Recent gaps first, then historical gaps. Every successful hour is durable.
            for ($i=0;$i<24 && count($targets)<$max;++$i) {
                $hour = $latest->modify("-$i hours")->format('Y-m-d\TH:00:00\Z');
                if (!$archive->hasHour($hour)) {
                    $targets[] = $hour;
                }
            }
            $cursor = $db->meta('backfill_hour', $latest->modify('-24 hours')->format('Y-m-d\TH:00:00\Z'));
            $date = new DateTimeImmutable($cursor);
            while ($date >= $floor && count($targets)<$max) {
                $hour = $date->format('Y-m-d\TH:00:00\Z');
                if (!$archive->hasHour($hour) && !in_array($hour,$targets,true)) {
                    $targets[] = $hour;
                }
                $date = $date->modify('-1 hour');
            }
            // Checkpoints, rather than the cursor, decide completion. Failed historical hours are retried.
            $errors = 0;
            foreach ($targets as $hour) {
                try {
                    $n=$archive->download($hour);
                    echo "$hour: $n observed events\n";
                } catch (Throwable $e) {
                    ++$errors;
                    fwrite(STDERR, "$hour: ".$e->getMessage()."\n");
                }
            }
            if ($errors === 0) {
                $db->setMeta('backfill_hour',$date->format('Y-m-d\TH:00:00\Z'));
            }
            if ($targets && $errors === count($targets)) {
                exit(2);
            }
            break;
        case 'discover':
            echo 'Discovered: '.$github->discover(max(0,(int) ($argv[2] ?? 5)))."\n";
            break;
        case 'refresh':
            echo json_encode($github->refresh(max(0,(int) ($argv[2] ?? 240)),max(1,(int) ($argv[3] ?? 240))),JSON_THROW_ON_ERROR)."\n";
            break;
        case 'export':
            $manifest = (new Exporter($db))->write($argv[2] ?? $root.'/state/public');
            echo json_encode($manifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
            break;
        case 'help':
            echo "Usage: php bin/atlas.php collect [hours] | discover [pages] | refresh [accounts] [seconds] | export [directory]\n";
            break;
        default:
            throw new RuntimeException('Unknown command');
    }
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage()."\n");
    exit(1);
}
