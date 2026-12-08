<?php
require_once __DIR__.'/readiness555_doubles.php';
require_once __DIR__.'/../includes/booking_maintenance.php';
$checks=0;function maintenanceCheck(bool $ok,string $label):void{global $checks;$checks++;if(!$ok)throw new RuntimeException('FAIL: '.$label);}
function rejectedMaintenance(callable $run): Throwable {try{$run();}catch(Throwable $e){return $e;}throw new LogicException('Expected maintenance failure');}
$artifacts=__DIR__.'/../output/playwright/readiness555';if(!is_dir($artifacts))mkdir($artifacts,0775,true);
$log=$artifacts.'/synthetic-maintenance-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.log';
$previousLog=ini_get('error_log');ini_set('error_log',$log);
try{
 $pdo=new Task555MaintenancePDO();$pdo->state->lastRun=500;
 $expiry=function($p){maintenanceCheck($p->state->lastRun===500,'completion not set before expiry');$p->events[]='expiry';$p->state->now+=10;return ['total'=>0];};
 $watch=function($p){maintenanceCheck($p->state->lastRun===500,'completion not set before watchdog');$p->events[]='watchdog';$p->state->now+=20;return ['notices'=>0];};
 $result=runLazyBookingMaintenance($pdo,$expiry,$watch);
 maintenanceCheck($result['status']==='ran'&&$pdo->state->lastRun===1030,'success timestamp is completion time');
 maintenanceCheck(array_search('completion',$pdo->events)>array_search('watchdog',$pdo->events),'stamp follows required work');
 maintenanceCheck($pdo->state->owner===null&&!$pdo->inTransaction(),'successful lock/transaction release');
 $never=function(){throw new LogicException('Throttled task executed');};
 maintenanceCheck(runLazyBookingMaintenance($pdo,$never,$never)['status']==='interval','duplicate request throttled');
 $pdo->state->now=1329;maintenanceCheck(runLazyBookingMaintenance($pdo,$never,$never)['status']==='interval','before 300 seconds throttled');
 $pdo->state->now=1330;maintenanceCheck(runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[])['status']==='ran','at permitted interval runs');
 $pdo=new Task555MaintenancePDO();$pdo->state->lastRun=500;
 rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,fn()=>throw new PDOException('SYNTHETIC_PRIVATE_SQL'),$never));
 maintenanceCheck($pdo->state->lastRun===500&&$pdo->state->owner===null,'failure before work keeps old completion and releases lock');
 maintenanceCheck(runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[])['status']==='ran','immediate next request retries failure');
 // Partial completion model: expiry commits individual transitions, while a
 // later watchdog failure must not mark the entire run successful. Deduplication
 // here models existing service/status checks and unique notification keys.
 $pdo=new Task555MaintenancePDO();$pdo->state->lastRun=500;$expiryCalls=0;
 $partialExpiry=function($p)use(&$expiryCalls){$expiryCalls++;if(!isset($p->state->transitions[7])){$p->state->transitions[7]='cancelled';$p->state->notifications['booking:7:expired:2']=true;}return ['total'=>1];};
 rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,$partialExpiry,fn()=>throw new RuntimeException('SYNTHETIC_PRIVATE_WATCHDOG')));
 maintenanceCheck(count($pdo->state->transitions)===1&&$pdo->state->lastRun===500,'partial work retained without false success');
 $watchdog=function($p){$p->state->notifications['watchdog:booking:8:admin:3']=true;return [];};
 maintenanceCheck(runLazyBookingMaintenance($pdo,$partialExpiry,$watchdog)['status']==='ran','retry resumes after partial completion');
 maintenanceCheck($expiryCalls===2&&count($pdo->state->transitions)===1&&count($pdo->state->notifications)===2,'model retry has no duplicate transitions/notifications');
 $pdo->state->now+=300;runLazyBookingMaintenance($pdo,$partialExpiry,$watchdog);
 maintenanceCheck(count($pdo->state->notifications)===2,'model recurring watchdog notices remain deduplicated');
 // Two disconnected PDO-shaped connections share only a controlled lock model.
 $state=new Task555MaintenanceState();$one=new Task555MaintenancePDO($state);$two=new Task555MaintenancePDO($state);
 runLazyBookingMaintenance($one,function($p)use($one,$two,$never){
   maintenanceCheck(runLazyBookingMaintenance($two,$never,$never)['status']==='locked','second connection excluded in advisory-lock model');
   maintenanceCheck(runLazyBookingMaintenance($one,$never,$never)['status']==='locked','same connection reentry blocked');return [];
 },fn()=>[]);
 maintenanceCheck($state->owner===null,'model competing attempt does not release owner lock');
 $pdo=new Task555MaintenancePDO();$pdo->transaction=true;
 rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[]));
 maintenanceCheck($pdo->transaction&&$pdo->rollbacks===0&&$pdo->state->owner===null,'caller transaction untouched');
 $pdo=new Task555MaintenancePDO();$pdo->nullLock=true;
 $error=rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[]));
 maintenanceCheck($error instanceof RuntimeException&&$pdo->state->lastRun===null,'NULL lock result treated as failure');
 $pdo=new Task555MaintenancePDO();$pdo->failCompletion=true;
 rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[]));
 maintenanceCheck($pdo->state->lastRun===null&&$pdo->state->owner===null,'completion-write failure stays retryable');
 $pdo->failCompletion=false;maintenanceCheck(runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[])['status']==='ran','retry after completion-write failure');
 $pdo=new Task555MaintenancePDO();rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,fn()=>false,$never));
 maintenanceCheck($pdo->state->lastRun===null&&$pdo->state->owner===null,'false task result cannot count as success');
 $pdo=new Task555MaintenancePDO();
 rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,function($p){$p->beginTransaction();throw new RuntimeException('SYNTHETIC_PRIVATE_ROLLBACK');},fn()=>[]));
 maintenanceCheck(!$pdo->inTransaction()&&$pdo->rollbacks===1,'incomplete task transaction rolled back');
 $pdo=new Task555MaintenancePDO();$pdo->failRelease=true;
 $original=rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,fn()=>throw new DomainException('SYNTHETIC_ORIGINAL_FAILURE'),fn()=>[]));
 maintenanceCheck($original instanceof DomainException&&$pdo->state->lastRun===null,'release failure does not replace original task failure');
 $pdo->failRelease=false;$pdo->state->owner=null; // model connection loss, not a real server termination
 maintenanceCheck(runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[])['status']==='ran','interrupted-run model recovers after connection lock release');
 $pdo=new Task555MaintenancePDO();$pdo->failRelease=true;
 rejectedMaintenance(fn()=>runLazyBookingMaintenance($pdo,fn()=>[],fn()=>[]));
 maintenanceCheck($pdo->state->lastRun!==null,'successful work remains completed if only lock release fails');
 maintenanceCheck(runNotificationPollMaintenance(new Task555MaintenancePDO(),fn()=>throw new PDOException('SYNTHETIC_PRIVATE_NOTIFY'))===false,'poll failure isolated from notification caller');
 $diagnostics=file_get_contents($log);
 foreach(['SYNTHETIC_PRIVATE','SYNTHETIC_ORIGINAL','SQLSTATE','stack trace'] as $private)maintenanceCheck(!str_contains($diagnostics,$private),'diagnostic confidentiality');
 maintenanceCheck(str_contains($diagnostics,'phase=notification_poll')&&str_contains($diagnostics,'phase=lock_release'),'useful failure phase diagnostics');
 $cron=file_get_contents(__DIR__.'/../cron/expire_bookings.php');
 maintenanceCheck(str_contains($cron,'http_response_code(500)')&&str_contains($cron,'A later run can retry.')&&!str_contains($cron,'->getMessage()'),'cron safe failure boundary');
 echo "PASS: {$checks} maintenance success/failure/retry/throttle/lock-model checks; no database connection.\n";
 echo 'Synthetic diagnostic artifact: '.basename($log)."\n";
}finally{ini_set('error_log',(string)$previousLog);}
