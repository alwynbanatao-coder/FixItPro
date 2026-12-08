<?php
// Pure scoring/sorting checks. No configuration, session or database connection.
require_once __DIR__.'/../includes/classes/WorkerRecommendationRanker.php';
$checks=0;
$check=function(bool $ok,string $label)use(&$checks){if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;};
$score=static fn($r,$n,$d,$online,$busy,$future=false)=>WorkerRecommendationRanker::score($r,$n,$d,$online,$busy,.4,.4,.2,3,3.5,25,$future);
foreach([false,true]as$future)foreach([false,true]as$online)foreach([false,true]as$busy)foreach([0,3,20]as$n)foreach([0,1,3.5,5]as$r)foreach([0,2,25,100]as$d){
    $s=$score($r,$n,$d,$online,$busy,$future);
    $expectedA=$future?1:($online?($busy?.3:1):0);
    $expected=.4*min(1,max(0,($n*$r+10.5)/($n+3)/5))+.4*(1-min($d/25,1))+.2*$expectedA;
    $check(abs($s['final_score']-$expected)<1e-12,'independent formula');
    $check($s['final_score']>=0&&$s['final_score']<=1,'total bounds');
    $check($s['availability_score']===$expectedA*1.0,'Candidate A availability');
}
foreach([['A',4.2,20,2,true,false,.8966956521739131],['B',4.8,30,1,false,false,.9585454545454545],['C',4.6,10,4,true,true,.8836923076923077]]as[$id,$r,$n,$d,$o,$b,$expected])$check(abs($score($r,$n,$d,$o,$b,true)['final_score']-$expected)<1e-12,'worked future example '.$id);
$before=strtotime('2026-11-04T15:59:59Z');$after=$before+1;
$check(WorkerRecommendationRanker::isFutureAppointment('2026-11-05',$before),'before Manila midnight');
$check(!WorkerRecommendationRanker::isFutureAppointment('2026-11-05',$after),'at Manila midnight becomes same day');
$check(!WorkerRecommendationRanker::isFutureAppointment('',$before),'unscheduled preserves presence');
$check(!WorkerRecommendationRanker::isFutureAppointment('2026-11-04',$before),'same day preserves presence');
$zone=date_default_timezone_get();date_default_timezone_set('America/New_York');
$check(!WorkerRecommendationRanker::isFutureAppointment('2026-11-05',$after),'Manila classification independent of PHP default timezone');date_default_timezone_set($zone);
$rows=[];foreach([[1,2.001],[2,2.000]]as[$id,$d]){$s=$score(4.5,6,$d,true,false);$rows[]=['id'=>$id,'score'=>$s['final_score'],'distance_km'=>$d,'bayesian_rating'=>$s['bayesian_rating'],'review_count'=>6,'hourly_rate'=>350];}
$check(round($rows[0]['score'],4)===round($rows[1]['score'],4),'fixture previously rounded to equal scores');
foreach(['recommended','distance','price_low','price_high']as$mode){$copy=$rows;WorkerRecommendationRanker::sort($copy,$mode);$check(array_column($copy,'id')===[2,1],'full precision '.$mode);}
$rows[1]=$rows[0];$rows[1]['id']=2;
foreach(['recommended','distance','rating','price_low','price_high']as$mode){$copy=array_reverse($rows);WorkerRecommendationRanker::sort($copy,$mode);$check(array_column($copy,'id')===[1,2],'exact tie uses ID '.$mode);}
echo "All $checks pure DSS scoring/sorting checks passed.\n";
