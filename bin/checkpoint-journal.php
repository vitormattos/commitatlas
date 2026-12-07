<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use CommitAtlas\CheckpointJournal;
try{
    switch($argv[1]??''){
        case 'build':
            if(count($argv)!==12)throw new RuntimeException('Invalid journal build arguments');
            $result=CheckpointJournal::build($argv[2],$argv[3],$argv[4],$argv[5],$argv[6],(int)$argv[7],(int)$argv[8],(int)$argv[9],(int)$argv[10],$argv[11]);
            echo json_encode($result,JSON_THROW_ON_ERROR)."\n";break;
        case 'replay':
            if(count($argv)!==4)throw new RuntimeException('Invalid journal replay arguments');
            $journal=json_decode(file_get_contents($argv[3].'/checkpoint-journal.json'),true,512,JSON_THROW_ON_ERROR);
            CheckpointJournal::replay($argv[2],$argv[3],$journal);
            echo "Verified logical checkpoint replay.\n";break;
        default:throw new RuntimeException('Unknown journal command');
    }
}catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}
