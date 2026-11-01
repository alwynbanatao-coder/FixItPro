<?php
require_once __DIR__.'/explanation55_bootstrap.php';
if(PHP_SAPI!=='cli-server'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(403);exit;}
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
if($path==='/__explanation55/fixture'){
    header('Content-Type: application/json');header('Cache-Control: no-store');
    echo file_get_contents(getenv('EXPLANATION55_PRIVATE_DIR').'/fixture.json');exit;
}
if($path==='/Skilledworkers2/assets/uploads/FixitProLogo-removebg-preview.png')return false;
if(preg_match('~/(?:tests|storage|db|docs|\.git)(?:/|$)|/assets/uploads/|/includes/config~',$path)){http_response_code(403);exit;}
return false;
