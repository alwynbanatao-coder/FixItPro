<?php
// Synthetic fixtures on the dedicated isolated test server only.
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/test_guard.php';
require __DIR__.'/../includes/auth.php';
require __DIR__.'/../includes/notification_workflows.php';
$pdo=getDB();
$identity=$pdo->query('SELECT DATABASE() db,@@port port,@@datadir dir,@@bind_address addr')->fetch();
$normal=static fn($path)=>strtolower(str_replace('\\','/',rtrim($path,'/\\')));
$expected=getenv('FIXITPRO_OFFER_TEST_DATADIR');
if(!$expected || DB_NAME!=='fixitpro_multiple_offers_test' || $identity['db']!==DB_NAME || (int)$identity['port']!==13316
    || $identity['addr']!=='127.0.0.1' || $normal($identity['dir'])!==$normal($expected)) throw new RuntimeException('Unsafe test database.');
$suffix=bin2hex(random_bytes(6));
$pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,'worker',1,1,NOW())")
    ->execute(['Synthetic Notification Worker',"cash-notification-$suffix@example.test",password_hash('Synthetic password',PASSWORD_DEFAULT)]);
$user=(int)$pdo->lastInsertId();
$stmt=$pdo->prepare('INSERT INTO notifications(user_id,type,title,message,dedupe_key) VALUES (?,\'booking\',?,?,?)');
foreach([
    ['Job Completed — Overtime Flagged for Review','Old billing notice','booking:123:overtime_review:456'],
    ['Billing Confirmed for Booking #123','Old confirmation',null],
    ['Booking Accepted','A valid booking notice','booking:124:accepted:456'],
] as [$title,$message,$key]) $stmt->execute([$user,$title,$message,$key]);
$feed=notificationFeed($pdo,$user,'worker');
if(count($feed['notifications'])!==1 || $feed['notifications'][0]['title']!=='Booking Accepted' || $feed['unread']!==1) throw new RuntimeException('Notification visibility regression.');
$q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=?');$q->execute([$user]);
if((int)$q->fetchColumn()!==3) throw new RuntimeException('Historical notifications were not preserved.');
$q=$pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0 AND '.visibleNotificationPredicate());$q->execute([$user]);
if((int)$q->fetchColumn()!==$feed['unread']) throw new RuntimeException('Header and feed unread counts differ.');
echo "PASS: retired billing notices are hidden, normal notifications remain visible, counts match, and records are retained.\n";
