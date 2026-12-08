<?php
require_once __DIR__.'/readiness555_doubles.php';
require_once __DIR__.'/../includes/worker_onboarding.php';
require_once __DIR__.'/../includes/classes/AppointmentValidator.php';
date_default_timezone_set('Asia/Manila');
$checks=0;function readyCheck(bool $ok,string $label):void{global $checks;$checks++;if(!$ok)throw new RuntimeException('FAIL: '.$label);}
$pdo=new Task555ReadinessPDO();
$user=['is_active'=>1,'email_verified_at'=>'synthetic-verified','is_verified'=>1];
$profile=['id'=>1,'service_lat'=>'10.6765','service_lng'=>'122.9509','is_available'=>0,'accepts_advance_booking'=>1];
$summary=workerOnboardingSummary($pdo,$user,$profile);
readyCheck($summary['ready'],'valid setup including Bacolod pin');
readyCheck(str_contains($summary['availability'],'advance'),'offline advance is preserved');
foreach([[null,null],[null,122.9509],['bad',122.9509],[NAN,122.9509],[91,181],[10.8,122.96],['',''],[0,0]] as [$lat,$lng]){
    $candidate=array_replace($profile,['service_lat'=>$lat,'service_lng'=>$lng,'lat'=>10.6765,'lng'=>122.9509]);
    $summary=workerOnboardingSummary($pdo,$user,$candidate);
    readyCheck(!$summary['ready'],'missing/invalid/outside pin is not ready');
    $pin=array_values(array_filter($summary['items'],fn($item)=>$item['label']==='Saved public service location'))[0];
    readyCheck(!$pin['done'] && $pin['url']==='/worker/profile.php#location-section','actionable service-pin predicate');
    readyCheck(!str_contains(json_encode($summary),'10.6765')&&!str_contains(json_encode($summary),'122.9509'),'no private GPS fallback or coordinate output');
}
readyCheck(!workerOnboardingSummary($pdo,array_replace($user,['is_verified'=>0]),$profile)['ready'],'pending/revoked approval not ready');
readyCheck(!workerOnboardingSummary($pdo,array_replace($user,['is_active'=>0]),$profile)['ready'],'inactive not ready');
readyCheck(!workerOnboardingSummary($pdo,array_replace($user,['email_verified_at'=>null]),$profile)['ready'],'email verification required');
readyCheck(!workerOnboardingSummary($pdo,$user,null)['ready'],'missing profile');
foreach(['services','days'] as $missing){$pdo->counts[$missing]=0;readyCheck(!workerOnboardingSummary($pdo,$user,$profile)['ready'],'missing service/hours');$pdo->counts[$missing]=$missing==='days'?7:1;}
$pdo->counts['documents']=0;$pdo->counts['certifications']=2;
readyCheck(workerOnboardingSummary($pdo,$user,$profile)['ready'],'no invented new document/certification gate after account approval');
$pdo->counts['documents']=1;$pdo->counts['certifications']=0;
$offlineOff=array_replace($profile,['accepts_advance_booking'=>0]);
readyCheck(workerOnboardingSummary($pdo,$user,$offlineOff)['ready'],'setup and presence remain separate');
readyCheck(str_contains(workerOnboardingSummary($pdo,$user,$offlineOff)['availability'],'turned off'),'offline no-advance wording');
readyCheck(str_contains(workerOnboardingSummary($pdo,$user,array_replace($profile,['accepts_advance_booking'=>null]))['availability'],'advance requests remain'),'legacy NULL advance default matches discovery');
$before=workerOnboardingSummary($pdo,$user,array_replace($profile,['service_lat'=>null]));$after=workerOnboardingSummary($pdo,$user,$profile);
readyCheck(!$before['ready']&&$after['ready'],'completing saved location updates readiness');
$pdo->worker=['user_id'=>2,'profile_id'=>1,'role'=>'worker','is_active'=>1,'is_verified'=>1,'email_verified_at'=>'synthetic','is_available'=>0,'accepts_advance_booking'=>1];
$clock=strtotime('2026-11-02 06:00:00');$validator=new AppointmentValidator($pdo,fn()=>$clock);
readyCheck(!$validator->validateAppointment(2,'2026-11-02 10:00:00',['estimated_duration_hours'=>2])['valid'],'offline not eligible today');
readyCheck($validator->validateAppointment(2,'2026-11-03 10:00:00',['estimated_duration_hours'=>2])['valid'],'offline permitted future appointment');
$pdo->worker['accepts_advance_booking']=0;
readyCheck(!$validator->validateAppointment(2,'2026-11-03 10:00:00',['estimated_duration_hours'=>2])['valid'],'offline opt-out remains ineligible');
echo "PASS: {$checks} worker readiness/pin/privacy/appointment checks using disconnected PDO doubles.\n";
