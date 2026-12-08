<?php
// Database-free source-loop equivalence, query-call counts and synthetic allocation benchmarks.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/readiness555_doubles.php';
require_once __DIR__.'/../includes/worker_onboarding.php';
require_once __DIR__.'/../includes/classes/AppointmentValidator.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
date_default_timezone_set('Asia/Manila');

function reviewCollector556(string $mode): Closure {
    $source=file_get_contents(__DIR__.'/../api/dss.php');
    $buffered='foreach ($rrStmt->fetchAll() as $rr) {';
    $streamed='while ($rr = $rrStmt->fetch()) {';
    $start=strpos($source,$buffered);
    if($start===false)$start=strpos($source,$streamed);
    $end=strpos($source,'    // 4. Batch fetch portfolio images',$start===false?0:$start);
    if($start===false||$end===false)throw new LogicException('Review collector source boundary changed.');
    $loop=substr($source,$start,$end-$start);
    if($mode!=='current')$loop=str_replace([$buffered,$streamed],$mode==='buffered'?$buffered:$streamed,$loop);
    // Evaluate only the delimited production transformation, never the endpoint/bootstrap.
    return eval('return static function ($rrStmt): array { $recentReviewsByWorker=[];'.$loop.'return $recentReviewsByWorker; };');
}
class Task556Rows {
    private Generator $rows;
    public int $reads=0;
    public function __construct(callable $make) { $this->rows=$make(); }
    public function fetch(): array|false {
        if(!$this->rows->valid())return false;
        $row=$this->rows->current();$this->rows->next();$this->reads++;return $row;
    }
    public function fetchAll(): array { $rows=[];while(($row=$this->fetch())!==false)$rows[]=$row;return $rows; }
}
function reviewRows556(int $count,int $workers=10): Generator {
    for($i=0;$i<$count;$i++)yield [
        'id'=>(string)($count-$i),'worker_id'=>(string)(1+$i%$workers),'rating'=>(string)(1+$i%5),
        'comment'=>str_repeat('Synthetic review only ',24).$i,'worker_reply'=>$i%2===0?null:'Synthetic reply',
        'created_at'=>'2026-11-02 06:00:00','customer_name'=>'Synthetic customer '.($i%7),
    ];
}
if(($argv[1]??'')==='--reviews') {
    $mode=$argv[2]??'';
    if(!in_array($mode,['buffered','streamed'],true))throw new InvalidArgumentException('Choose a fixed benchmark mode.');
    $collector=reviewCollector556($mode);$rows=new Task556Rows(fn()=>reviewRows556(50000));
    $startMemory=memory_get_usage(false);$start=hrtime(true);$result=$collector($rows);
    echo json_encode(['mode'=>$mode,'rows_read'=>$rows->reads,'retained'=>array_sum(array_map('count',$result)),
        'elapsed_ms'=>(hrtime(true)-$start)/1e6,'peak_growth_bytes'=>memory_get_peak_usage(false)-$startMemory,
        'result_sha256'=>hash('sha256',json_encode($result))],JSON_PRETTY_PRINT).PHP_EOL;
    exit;
}

$checks=0;
$check=function(bool $condition,string $message)use(&$checks){if(!$condition)throw new RuntimeException($message);$checks++;};
$before=reviewCollector556('buffered');$after=reviewCollector556('streamed');$current=reviewCollector556('current');
foreach([0,1,2,3,4,10,30,31,2000]as$count)foreach([1,3,10]as$workers){
    $make=fn()=>reviewRows556($count,$workers);$oldRows=new Task556Rows($make);$newRows=new Task556Rows($make);
    $expected=$before($oldRows);$actual=$after($newRows);
    $check($expected===$actual,'Review order/fields/types differ.');
    $check($current(new Task556Rows($make))===$expected,'Current production review output differs.');
    $check($oldRows->reads===$newRows->reads&&$newRows->reads===$count,'Rows silently skipped.');
    $check(array_sum(array_map('count',$actual))<=3*$workers,'Per-worker response limit changed.');
}
$special=[['id'=>'1','worker_id'=>'9','rating'=>5,'comment'=>'<script>synthetic</script> café 日本語','worker_reply'=>'','created_at'=>'2026-11-02 06:00:00','customer_name'=>'Synthetic'],
    ['id'=>2,'worker_id'=>9,'rating'=>null,'comment'=>null,'worker_reply'=>null,'created_at'=>'2026-11-02 06:00:00','customer_name'=>'Synthetic']];
$make=static function()use($special){yield from $special;};
$check($before(new Task556Rows($make))===$after(new Task556Rows($make)),'Null/Unicode/tied timestamp handling differs.');
class Task556NoBulkRows extends Task556Rows {
    public function fetchAll(): array { throw new LogicException('Current collector must not allocate all historical rows.'); }
}
$check($current(new Task556NoBulkRows($make))===$before(new Task556Rows($make)),'Current collector requires bulk hydration.');

class Task556CountingPDO extends Task555ReadinessPDO {
    public int $queries=0;
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        $this->queries++;
        if (str_contains($query,'JOIN worker_profiles') && str_contains($query,'u.id IN')) {
            return new Task555Statement(fn()=>[$this->worker]);
        }
        if (str_contains($query,'FROM worker_schedule') && str_contains($query,'weekday IN')) {
            return new Task555Statement(fn(array $params)=>[[
                'worker_id'=>$params[0],'weekday'=>$params[1],'is_working'=>1,
                'start_time'=>'08:00:00','end_time'=>'20:00:00',
            ]]);
        }
        if (str_contains($query,'SELECT ws.category_id,ws.hourly_rate FROM worker_services')) {
            return new Task555Statement(fn()=>[['category_id'=>1,'hourly_rate'=>350]]);
        }
        return parent::prepare($query,$options);
    }
}
$worker=['user_id'=>1,'profile_id'=>1,'name'=>'Synthetic worker','role'=>'worker','is_active'=>1,'is_verified'=>1,'email_verified_at'=>'synthetic',
    'hourly_rate'=>350,'minimum_billable_hours'=>1.5,'is_available'=>1,'accepts_advance_booking'=>1];
$metrics=[];
foreach([1,10,100]as$count){
    $pdo=new Task556CountingPDO();$pdo->worker=$worker;$validator=new AppointmentValidator($pdo,fn()=>strtotime('2026-11-02 06:00:00'));
    $start=hrtime(true);
    for($id=1;$id<=$count;$id++){
        foreach(['2026-11-03 08:00:00','2026-11-02 08:00:00']as$at){
            $result=$validator->validateAppointment($id,$at,['category_id'=>1,'estimated_duration_hours'=>2,'lat'=>10.6765,'lng'=>122.9509]);
            $check($result['valid'],'Synthetic future/same-day eligibility changed.');
        }
    }
    $check($pdo->queries===10*$count,'Unexpected selected-future plus first-today query-call count.');
    $metrics[]=['workers'=>$count,'validator_calls'=>2*$count,'query_preparations'=>$pdo->queries,'cpu_ms'=>(hrtime(true)-$start)/1e6];
}
$pdo=new Task556CountingPDO();$pdo->worker=$worker;$validator=new AppointmentValidator($pdo,fn()=>strtotime('2026-11-02 06:00:00'));
foreach(AppointmentValidator::STANDARD_SLOTS as$slot){$check($validator->validateAppointment(1,'2026-11-03 '.$slot.':00',['category_id'=>1])['valid'],'Future slot fixture invalid.');}
$check($pdo->queries===25,'Five category-validated slots should execute 25 queries.');
$pdo->worker['is_available']=0;
$check(!$validator->validateAppointment(1,'2026-11-02 08:00:00')['valid'],'Offline immediate policy changed.');
$check($validator->validateAppointment(1,'2026-11-03 08:00:00')['valid'],'Offline advance policy changed.');
$pdo->worker['is_verified']=0;
$check(!$validator->validateAppointment(1,'2026-11-03 08:00:00')['valid'],'Stale approval was cached.');
$pdo=new Task556CountingPDO();$pdo->worker=$worker;
$slots=(new BookingService($pdo,0,'guest'))->getAvailableSlots(1,date('Y-m-d',strtotime('+1 day')),2);
$check($slots['available_count']===5&&$slots['total_slots']===5,'Slot API service fixture changed.');
$check($pdo->queries===6,'Five slots should share a single batch, worker lookup and service-rate lookup.');
$metrics[]=['function'=>'BookingService::getAvailableSlots','slots'=>5,'query_preparations'=>$pdo->queries,'scope'=>'real service method, disconnected PDO, tomorrow relative to server clock'];

$boundary=getBacolodBoundaryPolygon();$start=hrtime(true);$json=json_encode($boundary);$serializationMs=(hrtime(true)-$start)/1e6;
$metrics[]=['boundary_vertices'=>count($boundary),'polygon_json_bytes'=>strlen($json),'serialization_ms'=>$serializationMs];
foreach([10,1000,10000]as$count){
    $messages=[];
    for($i=1;$i<=$count;$i++)$messages[]=['id'=>$i,'message'=>str_pad('Synthetic message only',512,'.'),'created_at'=>'2026-11-02 06:00:00','is_mine'=>false,'time'=>'6:00 AM'];
    $start=hrtime(true);$payload=json_encode(['success'=>true,'messages'=>$messages]);
    $metrics[]=['synthetic_initial_chat_messages'=>$count,'message_bytes_each'=>512,'json_bytes'=>strlen($payload),'serialization_ms'=>(hrtime(true)-$start)/1e6];
    unset($messages,$payload);
}
echo "PASS: {$checks} database-free review-equivalence and validator-query checks.\n";
echo json_encode(['scope'=>'disconnected PDO calls and PHP CPU only; no database/network/HTTP timings','metrics'=>$metrics],JSON_PRETTY_PRINT).PHP_EOL;
