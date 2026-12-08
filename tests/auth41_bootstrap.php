<?php
// Only the explicit isolated CLI/CLI-server launch can install this test transport.
require_once __DIR__.'/test_http_guard.php';
if (!in_array(DB_NAME,['fixitpro_auth41_test','fixitpro_profile42_test','fixitpro_phase4_integration_test','fixitpro_discovery52_test','fixitpro_eligibility53_test','fixitpro_scoring54_test','fixitpro_explanation55_test','fixitpro_phase5_final_run_test'],true) || !in_array(PHP_SAPI,['cli','cli-server'],true)) {http_response_code(503);exit('Isolated auth test required.');}
$private=getenv('AUTH41_PRIVATE_DIR');
if(!$private || !is_dir($private) || str_starts_with(str_replace('\\','/',$private),str_replace('\\','/',dirname(__DIR__))))throw new RuntimeException('External private test directory required.');
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT']=static function(string $to,string $subject,string $html)use($private):bool {
    if(!str_ends_with($to,'@example.test'))throw new RuntimeException('Synthetic test mail recipient required.');
    if(is_file($private.'/mail-failure'))return false;
    // This private synthetic mailbox is never a server/application log or screenshot.
    $file=$private.'/mail-'.hash('sha256',$to).'.json';
    $prior=is_file($file)?json_decode(file_get_contents($file),true):[];
    file_put_contents($file,json_encode(['html'=>$html,'count'=>(int)($prior['count']??0)+1]),LOCK_EX);return true;
};
