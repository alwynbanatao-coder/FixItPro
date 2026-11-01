<?php
// Test-only source adapter. No production clock, OS clock, database clock or eligibility override.
require_once __DIR__.'/phase5_final_bootstrap.php';
if(PHP_SAPI!=='cli-server'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1')throw new RuntimeException('Loopback test server required.');
$fixture=json_decode(file_get_contents(getenv('PHASE5_FINAL_PRIVATE_DIR').'/fixture.json'),true);
$controlledNow=(new DateTimeImmutable($fixture['date'].' 06:00:00',new DateTimeZone('Asia/Manila')))->getTimestamp();
$source=file_get_contents(__DIR__.'/../api/dss.php');
$replacements=[
    'WorkerRecommendationRanker::isFutureAppointment($reqDate)' => 'WorkerRecommendationRanker::isFutureAppointment($reqDate, '.$controlledNow.')',
    'new AppointmentValidator($pdo)' => 'new AppointmentValidator($pdo, static fn(): int => '.$controlledNow.')',
    "date('Y-m-d')" => "date('Y-m-d', ".$controlledNow.")",
];
foreach($replacements as $from=>$to){if(substr_count($source,$from)!==1)throw new RuntimeException('DSS source changed; review test clock instrumentation.');$source=str_replace($from,$to,$source);}
$source=str_replace('__DIR__',var_export(dirname(__DIR__).'/api',true),$source);
header('X-Phase5-Test-Time: '.date('c',$controlledNow));
eval('?>'.$source);
