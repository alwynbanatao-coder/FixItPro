<?php
// Explicitly authorized QA target. Never includes local credentials or application bootstrap.
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/../tools/release_filter.php';
$target='fixitpro_phase557_final_test';
$base=$argv[1]??'';
$allowed=realpath('C:/Users/empoy/.codex/visualizations/2026/10/31/01a190aa-7c20-7a22-9c48-4eee59a6ed98');
$base=realpath($base);
if(!$base||!$allowed||!str_starts_with(str_replace('\\','/',$base),str_replace('\\','/',$allowed).'/qa557-')||is_link($base))throw new RuntimeException('Verified new QA root required.');
$stage=$base.'/Skilledworkers2';$private=$base.'-private';
if(file_exists($stage)||file_exists($private))throw new RuntimeException('Refusing to overwrite QA directories.');
$root=dirname(__DIR__);$sql=file_get_contents($root.'/db/install.sql');
$plain=preg_replace('~/\*.*?\*/|--[^\r\n]*~s','',$sql);
foreach(explode(';',$plain)as$statement){
    $statement=trim($statement);if($statement==='')continue;
    if(!preg_match('~^(?:CREATE TABLE IF NOT EXISTS `[a-z_]+`\s*\(|INSERT INTO `categories`\s*\()~D',$statement))throw new RuntimeException('Unreviewed installer statement.');
    if(preg_match('~\b(?:USE|SOURCE|OUTFILE|INFILE|DATABASE|CALL|GRANT)\b|`[a-z_]+`\s*\.~i',$statement))throw new RuntimeException('Installer isolation review failed.');
}
// Executable MySQL comments must contain only session/export SET statements.
preg_match_all('~/\*!\d+\s*(.*?)\*/~s',$sql,$comments);
foreach($comments[1]as$command)if(!preg_match('~^SET\s+(?:@|[A-Z_])~i',$command)||preg_match('~\bGLOBAL\b|;~i',$command))throw new RuntimeException('Unreviewed executable SQL comment.');
mkdir($stage,0700);mkdir($private,0700);mkdir($private.'/sessions',0700);mkdir($private.'/mail',0700);
$copied=[];$adapted=[];
$oldNames=['fixitpro_auth41_test','fixitpro_profile42_test','fixitpro_phase4_integration_test','fixitpro_discovery52_test','fixitpro_eligibility53_test','fixitpro_scoring54_test','fixitpro_explanation55_test','fixitpro_phase5_final_run_test'];
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS))as$file){
    if(!$file->isFile()||$file->isLink())continue;
    $relative=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
    $test=str_starts_with($relative,'tests/')&&preg_match('~\.(php|js)$~',$relative);
    if(!includeReleaseFile($relative)&&!$test)continue;
    if(preg_match('~(?:^|/)(?:config\.local\.php|\.env[^/]*|private|storage|output|\.agents|\.codex|\.impeccable)(?:/|$)~i',$relative))continue;
    $destination=$stage.'/'.$relative;if(!is_dir(dirname($destination)))mkdir(dirname($destination),0700,true);
    if($test){$source=file_get_contents($file->getPathname());$updated=str_replace($oldNames,$target,$source);file_put_contents($destination,$updated);if($updated!==$source)$adapted[]=$relative;}
    else copy($file->getPathname(),$destination);
    $copied[]=$relative;
}
file_put_contents($base.'/stage-manifest.json',json_encode(['database'=>$target,'source_root'=>$root,'stage'=>$stage,'private'=>$private,'files'=>$copied,'test_name_adaptations'=>$adapted],JSON_PRETTY_PRINT));
// No default database selected: the only server metadata check names the authorized target.
try{$pdo=new PDO('mysql:host=127.0.0.1;port=3307;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
catch(Throwable $e){throw new RuntimeException('QA database connection unavailable; no database initialized.');}
if($pdo->query('SELECT DATABASE()')->fetchColumn()!==null)throw new RuntimeException('Unexpected server connection database.');
$q=$pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');$q->execute([$target]);
if($q->fetchColumn()!==false)throw new RuntimeException('Authorized database already exists; refusing initialization.');
$pdo->exec('CREATE DATABASE `fixitpro_phase557_final_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo=new PDO('mysql:host=127.0.0.1;port=3307;dbname='.$target.';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($pdo->query('SELECT DATABASE()')->fetchColumn()!==$target)throw new RuntimeException('Connected database mismatch before initialization.');
$pdo->exec($sql);
echo json_encode(['database'=>$target,'tables'=>(int)$pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn(),'stage'=>$stage,'private'=>$private,'copied_files'=>count($copied),'adapted_test_files'=>count($adapted),'installer_sha256'=>hash('sha256',$sql)],JSON_PRETTY_PRINT).PHP_EOL;
