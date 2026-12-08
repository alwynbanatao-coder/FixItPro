<?php
ob_start();
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/booking_reviews.php';
$pdo=getDB();
if (!in_array($pdo->query('SELECT DATABASE()')->fetchColumn(),['fixitpro_lifecycle37_test','fixitpro_phase4_integration_test'],true)) throw new RuntimeException('Isolated lifecycle database required.');
$input=['punctuality_rating'=>'5','quality_rating'=>'4','communication_rating'=>'3','comment'=>'Synthetic completed service review'];
if (($argv[1]??'')==='race') {
    if(isset($argv[4]))foreach(['punctuality_rating','quality_rating','communication_rating']as$field)$input[$field]=$argv[4];
    try { echo submitBookingReview($pdo,(int)$argv[2],(int)$argv[3],$input)?'created':'duplicate'; }
    catch(Throwable $e) { echo 'failed';exit(1); } exit;
}
$checks=0;
function lifecycleCheck(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;echo "PASS: $label\n";}
function lifecycleReject(callable $fn):bool {try{$fn();return false;}catch(InvalidArgumentException|DomainException $e){return true;}}
$tag=bin2hex(random_bytes(6));$ids=[];
foreach(['customer','stranger','worker']as$role){$actual=$role==='stranger'?'customer':$role;$pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')->execute(['Lifecycle Review Synthetic',"lifecycle37-review-$tag-$role@example.test",password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT),$actual]);$ids[$role]=(int)$pdo->lastInsertId();}
$pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours) VALUES (?,350,1.5)')->execute([$ids['worker']]);
$category=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 LIMIT 1')->fetchColumn();
$make=function(string $status='completed')use($pdo,$ids,$category):int{$pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,status,address,hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,pricing_method,total_price,duration_hours) VALUES (?,?,?,NOW(),?,'Synthetic review destination',350,1.5,1,525,'hourly',525,1.5)")->execute([$ids['customer'],$ids['worker'],$category,$status]);return(int)$pdo->lastInsertId();};
$count=function(string $table,int $booking)use($pdo):int{$q=$pdo->prepare('SELECT COUNT(*) FROM '.$table.' WHERE booking_id=?');$q->execute([$booking]);return(int)$q->fetchColumn();};
$id=$make();lifecycleCheck(submitBookingReview($pdo,$ids['customer'],$id,$input),'completed owning customer submits review');
$q=$pdo->prepare('SELECT rating,punctuality_rating,quality_rating,communication_rating FROM reviews WHERE booking_id=?');$q->execute([$id]);$r=$q->fetch();
lifecycleCheck((int)$r['rating']===4&&(int)$r['punctuality_rating']===5&&(int)$r['quality_rating']===4&&(int)$r['communication_rating']===3,'existing three-score rounding preserved');
lifecycleCheck(!submitBookingReview($pdo,$ids['customer'],$id,$input)&&$count('reviews',$id)===1,'repeated review is idempotent');
$q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key=?');$q->execute(['booking:'.$id.':customer_review:'.$ids['worker']]);lifecycleCheck((int)$q->fetchColumn()===1,'one review notification');
lifecycleCheck((float)$pdo->query('SELECT avg_rating FROM worker_profiles WHERE user_id='.$ids['worker'])->fetchColumn()===4.0,'rating cache matches committed review');
$q=$pdo->prepare('SELECT hourly_rate_snapshot,minimum_billable_hours_snapshot,estimated_duration_hours,estimated_labor_cost,total_price FROM bookings WHERE id=?');$q->execute([$id]);$b=$q->fetch();lifecycleCheck((float)$b['hourly_rate_snapshot']===350.0&&(float)$b['minimum_billable_hours_snapshot']===1.5&&(int)$b['estimated_duration_hours']===1&&(float)$b['estimated_labor_cost']===525.0&&(float)$b['total_price']===525.0,'review cannot change booking pricing');
$other=$make();lifecycleCheck(lifecycleReject(fn()=>submitBookingReview($pdo,$ids['stranger'],$other,$input)),'other customer rejected');
lifecycleCheck(lifecycleReject(fn()=>submitBookingReview($pdo,$ids['worker'],$other,$input)),'worker cannot review own service');
foreach(['pending','accepted','arrived','in_progress','cancelled','declined','overdue','reschedule_requested']as$status){$bad=$make($status);lifecycleCheck(lifecycleReject(fn()=>submitBookingReview($pdo,$ids['customer'],$bad,$input)),'review blocked for '.$status);}
foreach(['0','6','1.5','2oops',[],null]as$bad){$data=$input;$data['quality_rating']=$bad;lifecycleCheck(lifecycleReject(fn()=>submitBookingReview($pdo,$ids['customer'],$other,$data)),'invalid review score rejected: '.gettype($bad));}
$pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$ids['customer']]);lifecycleCheck(lifecycleReject(fn()=>submitBookingReview($pdo,$ids['customer'],$other,$input)),'inactive customer rejected under lock');$pdo->prepare('UPDATE users SET is_active=1 WHERE id=?')->execute([$ids['customer']]);
class FailingReviewNotificationPDO extends PDO {
    public function prepare(string $query,array $options=[]):PDOStatement|false {if(str_contains($query,'INSERT INTO notifications'))throw new RuntimeException('Synthetic notification storage failure');return parent::prepare($query,$options);}
}
$failing=new FailingReviewNotificationPDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4',DB_USER,DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if($failing->query('SELECT DATABASE()')->fetchColumn()!==DB_NAME)throw new RuntimeException('Wrong fault-test database');
$failedInput=$input;$failedInput['quality_rating']='1';$failedInput['punctuality_rating']='1';$failedInput['communication_rating']='1';$threw=false;
try{submitBookingReview($failing,$ids['customer'],$other,$failedInput);}catch(RuntimeException $e){$threw=true;}
lifecycleCheck($threw&&!$failing->inTransaction(),'dependent storage failure rolls transaction back');
lifecycleCheck($count('reviews',$other)===0&&(float)$pdo->query('SELECT avg_rating FROM worker_profiles WHERE user_id='.$ids['worker'])->fetchColumn()===4.0,'review and rating-cache writes rolled back together');
lifecycleCheck(submitBookingReview($pdo,$ids['customer'],$other,$input),'failed submission can be safely retried');
$race=$make();$processes=[];$logs=[];
for($i=0;$i<2;$i++){$log=tmpfile();$p=proc_open([PHP_BINARY,__FILE__,'race',(string)$ids['customer'],(string)$race],[0=>['pipe','r'],1=>$log,2=>$log],$pipes);fclose($pipes[0]);$processes[]=$p;$logs[]=$log;}
$out=[];foreach($processes as$i=>$p){$exit=proc_close($p);rewind($logs[$i]);$out[]=trim(stream_get_contents($logs[$i]));fclose($logs[$i]);lifecycleCheck($exit===0,'concurrent review request completed safely');}
sort($out);lifecycleCheck($out===['created','duplicate']&&$count('reviews',$race)===1,'two independent connections commit one review');
$q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key=?');$q->execute(['booking:'.$race.':customer_review:'.$ids['worker']]);lifecycleCheck((int)$q->fetchColumn()===1,'concurrent reviews create one notification');
$parallel=[$make(),$make()];$processes=[];$logs=[];
foreach($parallel as$i=>$bookingId){$log=tmpfile();$p=proc_open([PHP_BINARY,__FILE__,'race',(string)$ids['customer'],(string)$bookingId,$i===0?'1':'5'],[0=>['pipe','r'],1=>$log,2=>$log],$pipes);fclose($pipes[0]);$processes[]=$p;$logs[]=$log;}
foreach($processes as$i=>$p){$exit=proc_close($p);rewind($logs[$i]);$text=trim(stream_get_contents($logs[$i]));fclose($logs[$i]);lifecycleCheck($exit===0&&$text==='created','concurrent distinct-booking review committed');}
$q=$pdo->prepare('SELECT avg_rating,(SELECT AVG(rating) FROM reviews WHERE worker_id=? AND is_hidden=0) AS actual FROM worker_profiles WHERE user_id=?');$q->execute([$ids['worker'],$ids['worker']]);$rating=$q->fetch();lifecycleCheck(abs((float)$rating['avg_rating']-(float)$rating['actual'])<0.005,'serialized distinct reviews preserve aggregate rating cache');
echo "All $checks lifecycle integration checks passed on ".DB_NAME.". Synthetic records retained.\n";
