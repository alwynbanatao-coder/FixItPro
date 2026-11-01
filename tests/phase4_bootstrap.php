<?php
require_once __DIR__.'/test_http_guard.php';
if(DB_NAME!=='fixitpro_phase4_integration_test'||!in_array(PHP_SAPI,['cli','cli-server'],true)){http_response_code(503);exit('Phase 4 isolated database required.');}
$private=getenv('PHASE4_PRIVATE_DIR');if(!$private||!is_dir($private))throw new RuntimeException('External private fixture directory required.');
putenv('AUTH41_PRIVATE_DIR='.$private);putenv('AUTH42_PRIVATE_DIR='.$private);
require_once __DIR__.'/auth41_bootstrap.php';
