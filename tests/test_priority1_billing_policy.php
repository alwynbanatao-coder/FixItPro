<?php
require_once __DIR__.'/priority1_bootstrap.php';
require_once __DIR__.'/../includes/classes/BookingPricing.php';
$pdo = priority1Connection();

if (($argv[1] ?? '') === 'view') {
    priority1Session((int)$argv[3]);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/Skilledworkers2-backup-20261122/'.$argv[2];
    $_GET = ['q'=>$argv[4], 'booking_id'=>$argv[4]];
    $view = match ($argv[2]) {
        'customer/history.php' => '/customer/history.php',
        'admin/bookings.php' => '/admin/bookings.php',
        'worker/dashboard.php' => '/worker/dashboard.php',
        default => throw new RuntimeException('Unexpected view.'),
    };
    ob_start();
    require __DIR__.'/..'.$view;
    exit;
}

$snapshot = ['pricing_method'=>'hourly','hourly_rate_snapshot'=>'500.00','minimum_billable_hours_snapshot'=>1,'estimated_duration_hours'=>2];
foreach ([27000=>3750.0,28800=>4000.0,28801=>null,36000=>null] as $seconds=>$price) {
    $bill = BookingPricing::finalBilling($snapshot,$seconds);
    priority1Check($bill['review'] === (int)($price === null) && $bill['price'] === $price
        && ($price !== null || $bill['billable_hours'] === null), "$seconds seconds follows the review threshold");
}
priority1Check(BookingPricing::finalBilling([],1800)['review'] === 1, 'Missing historical pricing still requires review');
priority1Check(BookingPricing::finalBilling(array_replace($snapshot,['hourly_rate_snapshot'=>'99999999.99']),7200)['review'] === 1, 'Overflow still requires review');
$customer = priority1User($pdo,'customer');
$worker = priority1User($pdo,'worker');
$pdo->prepare('INSERT INTO worker_profiles (user_id) VALUES (?)')->execute([$worker]);
$admin = priority1User($pdo,'admin');
$category = (int)$pdo->query('SELECT MIN(id) FROM categories')->fetchColumn();
$pdo->prepare("INSERT INTO bookings (customer_id,worker_id,category_id,scheduled_at,address,status,started_at,completed_at,
    actual_duration_hours,requires_admin_review,estimated_labor_cost)
    VALUES (?,?,?,NOW(),'Synthetic address','completed',DATE_SUB(NOW(),INTERVAL 28801 SECOND),NOW(),8.00,1,12345.67)")
    ->execute([$customer,$worker,$category]);
$id = (string)$pdo->lastInsertId();
$history = priority1Collect(priority1Spawn(__FILE__,['view','customer/history.php',(string)$customer,$id]));
priority1Check(str_contains($history,'Billing under review') && str_contains($history,'Wait for the final labor amount before paying in cash.')
    && !str_contains($history,'Est. ₱12,345.67'), 'Customer sees billing pending in place of a price');
$workerView = priority1Collect(priority1Spawn(__FILE__,['view','worker/dashboard.php',(string)$worker,$id]));
priority1Check(str_contains($workerView,'Work complete') && str_contains($workerView,'Billing under review')
    && str_contains($workerView,'Wait for the final labor amount before collecting cash.'), 'Worker sees completed work with payment waiting for review');
$monitor = priority1Collect(priority1Spawn(__FILE__,['view','admin/bookings.php',(string)$admin,$id]));
priority1Check(str_contains($monitor,'Billing Review Required') && str_contains($monitor,'Review Price')
    && str_contains($monitor,'Work over 8 hours requires review.') && !str_contains($monitor,'12h Flagged'), 'Admin sees a review action and the correct threshold');
