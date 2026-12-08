<?php
// Isolated synthetic pre-migration schema only; never use the live server.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/test_guard.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/classes/BookingService.php';
$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE() AS db,@@port AS port,@@datadir AS dir,@@bind_address AS addr')->fetch();
$normal = static fn($path) => strtolower(str_replace('\\','/',rtrim($path,'/\\')));
$expected = getenv('FIXITPRO_OFFER_TEST_DATADIR');
if ($identity['db'] !== 'fixitpro_offers_disabled_test' || DB_NAME !== $identity['db'] || (int)$identity['port'] !== 13316
    || $identity['addr'] !== '127.0.0.1' || !$expected) throw new RuntimeException('Wrong isolated database.');
if ($normal($identity['dir']) !== $normal($expected)) throw new RuntimeException('Wrong isolated server.');
$column = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='status'")->fetchColumn();
if (str_contains($column, "'unavailable_conflict'")) throw new RuntimeException('Test requires the unmodified pre-offers schema.');
$count = 0;
$check = static function(bool $ok,string $label) use (&$count): void { if (!$ok) throw new RuntimeException('FAIL: '.$label); ++$count; echo 'PASS: '.$label.PHP_EOL; };
putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS');
$check(!AppointmentValidator::multipleOffersEnabled($pdo), 'feature is disabled when unset');
putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS=1');
$rejected = false;
try { AppointmentValidator::multipleOffersEnabled($pdo); } catch (RuntimeException $e) { $rejected = true; }
$check($rejected, 'enabling without schema fails closed');
putenv('FIXITPRO_MULTIPLE_BOOKING_OFFERS');
$suffix=bin2hex(random_bytes(6)); $ids=[];
foreach (['w1'=>'worker','w2'=>'worker','c1'=>'customer','c2'=>'customer'] as $key=>$role) {
    $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')
        ->execute(['Synthetic '.$key,"$suffix-$key@example.test",password_hash('Synthetic fixture password',PASSWORD_DEFAULT),$role]);
    $ids[$key]=(int)$pdo->lastInsertId();
}
$category=(int)$pdo->query('SELECT id FROM categories WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
if (!$category) throw new RuntimeException('No synthetic category in installer.');
foreach (['w1','w2'] as $key) {
    $pdo->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_lat,service_lng) VALUES (?,350,1,1,1,10.6765,122.9509)')->execute([$ids[$key]]);
    $profile=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_services(worker_id,category_id) VALUES (?,?)')->execute([$profile,$category]);
    for($day=0;$day<7;$day++) $pdo->prepare("INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,1,'08:00','20:00')")->execute([$profile,$day]);
}
$date=date('Y-m-d 08:00:00',strtotime('+5 days'));
$make=static function(string $customer,string $worker) use($pdo,$ids,$category,$date): int {
    $result=(new BookingService($pdo,$ids[$customer],ROLE_CUSTOMER))->createBooking($ids[$customer],$ids[$worker],$category,$date,'Synthetic legacy request','Synthetic address',10.6765,122.9509,null,false,2,true);
    return (int)$result['booking_id'];
};
$fetch=static function(int $id) use($pdo): array { $s=$pdo->prepare('SELECT * FROM bookings WHERE id=?'); $s->execute([$id]); return $s->fetch(); };
$first=$make('c1','w1'); $blocked=false;
try { $make('c2','w1'); } catch (Throwable $e) { $blocked=true; }
$check($blocked, 'unexpired pending request retains the legacy worker reservation');
$other=$make('c1','w2');
$check($fetch($first)['status']==='pending' && $fetch($other)['status']==='pending', 'other-worker booking remains available under legacy rules');
(new BookingService($pdo,$ids['w1'],ROLE_WORKER))->accept($fetch($first));
$check($fetch($first)['status']==='accepted' && $fetch($other)['status']==='pending', 'legacy acceptance works without the new status and leaves other worker unchanged');
$check((int)$pdo->query("SELECT COUNT(*) FROM system_jobs WHERE job_key='booking-offer-scheduling'")->fetchColumn()===0, 'disabled feature does not create a scheduling guard row');
echo "All $count feature-switch checks passed.\n";
