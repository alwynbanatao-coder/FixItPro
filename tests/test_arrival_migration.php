<?php
require_once __DIR__.'/test_guard.php';
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/db.php';
$pdo=getDB();
if(!preg_match('/_test$/D',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()))throw new RuntimeException('Test database required');
if((int)$pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)throw new RuntimeException('An empty test database is required; refusing to overwrite');
$schema=file_get_contents(__DIR__.'/../db/install.sql');
// Model the pre-3.4 schema in a fresh database, without dropping any objects.
$old=str_replace(["  `destination_confirmed` tinyint(1) NOT NULL DEFAULT 0,\n","  `booking_id` int(11) DEFAULT NULL,\n"],'',str_replace("\r\n","\n",$schema),$removed);
if($removed!==2)throw new RuntimeException('Unexpected installer schema');
$pdo->exec($old);
foreach(['customer','worker']as$role){$q=$pdo->prepare('INSERT INTO users(name,email,password,role,is_active) VALUES (?,?,?,?,1)');$q->execute(['Synthetic Migration '.ucfirst($role),'migration34-'.$role.'@example.test','synthetic-unused',$role]);$ids[$role]=(int)$pdo->lastInsertId();}
$category=(int)$pdo->query('SELECT id FROM categories LIMIT 1')->fetchColumn();
$pdo->prepare("INSERT INTO bookings(customer_id,worker_id,category_id,scheduled_at,address,lat,lng,status,hourly_rate_snapshot,estimated_duration_hours) VALUES (?,?,?,NOW(),'Synthetic approximate destination',10.6765,122.9509,'accepted',500,3)")->execute([$ids['customer'],$ids['worker'],$category]);
$pdo->prepare('INSERT INTO worker_locations(worker_id,lat,lng,accuracy_m,fix_timestamp_ms) VALUES (?,10.6765,122.9509,20,1000)')->execute([$ids['worker']]);
$before=$pdo->query('SELECT id,customer_id,worker_id,category_id,lat,lng,status,hourly_rate_snapshot,estimated_duration_hours FROM bookings')->fetchAll();
$location=$pdo->query('SELECT worker_id,lat,lng,accuracy_m,fix_timestamp_ms FROM worker_locations')->fetchAll();
$sql=file_get_contents(__DIR__.'/../db/migration_phase3_task34_arrival.sql');
$pdo->exec($sql);$pdo->exec($sql);
if($before!==$pdo->query('SELECT id,customer_id,worker_id,category_id,lat,lng,status,hourly_rate_snapshot,estimated_duration_hours FROM bookings')->fetchAll())throw new RuntimeException('Booking data changed');
if($location!==$pdo->query('SELECT worker_id,lat,lng,accuracy_m,fix_timestamp_ms FROM worker_locations')->fetchAll())throw new RuntimeException('GPS data changed');
if((int)$pdo->query('SELECT destination_confirmed FROM bookings')->fetchColumn()!==0||$pdo->query('SELECT booking_id FROM worker_locations')->fetchColumn()!==null)throw new RuntimeException('Historical evidence must remain unconfirmed');
echo 'PASS: populated pre-3.4 migration and repeat application preserve records/pricing/GPS; historical destinations and fixes remain unconfirmed on '.DB_NAME.".\n";
