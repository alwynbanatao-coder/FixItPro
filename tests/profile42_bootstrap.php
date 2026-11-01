<?php
require_once __DIR__.'/test_http_guard.php';
if(DB_NAME!=='fixitpro_profile42_test'||!in_array(PHP_SAPI,['cli','cli-server'],true)){http_response_code(503);exit('Profile test database required.');}
$private=getenv('AUTH42_PRIVATE_DIR');
if(!$private||!is_dir($private))throw new RuntimeException('External private fixture directory required.');
putenv('AUTH41_PRIVATE_DIR='.$private);
require_once __DIR__.'/auth41_bootstrap.php';
