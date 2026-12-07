<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use CommitAtlas\Archive;
$cases=[
    '{"actor":{"id":42,"login":"user"},"type":"PushEvent","created_at":"2026-02-01T06:00:00Z","payload":{"action":"opened"},"id":"123"}',
    '{"actor":{"id":1,"id":2,"login":"user"},"id":"1","id":"2"}',
    '{"actor":{"id":42,"login":"a\u0062"},"type":"PushEvent","created_at":"2026-02-01T06:00:00Z","payload":null,"id":123}',
    '{"actor":{"id":9223372036854775808,"login":"a"},"id":9223372036854775808}',
    '{"payload":{"action":"\uD83D\uDE00"},"id":-0,"actor":{"id":1}}',
    '{"id":1} trailing','{"id":1,}','{"id":"\uD800"}','{"id":01}','{"id":1}{"id":2}',
    '', 'null','[]','1','"str"',
];
$fast=Archive::fastJsonEnabled();
foreach($cases as $line){
    $nativeOk=true;$fastOk=true;$native=null;$actual=null;
    try{$native=Archive::decodeEvent($line,false);}catch(JsonException $e){$nativeOk=false;}
    try{$actual=Archive::decodeEvent($line,$fast);}catch(JsonException $e){$fastOk=false;}
    if($nativeOk!==$fastOk||($nativeOk&&$native!==$actual))
        throw new RuntimeException('Archive decoder parity failure');
}
echo 'Archive decoder parity passed ('.($fast?'SIMD':'native fallback').').',PHP_EOL;
