<?php


require_once __DIR__ . '/test_guard.php';
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/WorkerRecommendationRanker.php';

function checkPolicy(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec("
    CREATE TABLE users (
        id INTEGER PRIMARY KEY, name TEXT, role TEXT, is_active INTEGER,
        is_verified INTEGER, email_verified_at TEXT
    );
    CREATE TABLE worker_profiles (
        id INTEGER PRIMARY KEY, user_id INTEGER, hourly_rate REAL, is_available INTEGER,
        accepts_advance_booking INTEGER, service_radius_km REAL, minimum_billable_hours REAL DEFAULT 2,
        service_lat REAL, service_lng REAL, lat REAL, lng REAL
    );
    CREATE TABLE categories (id INTEGER PRIMARY KEY, name TEXT, is_active INTEGER);
    CREATE TABLE worker_services (worker_id INTEGER, category_id INTEGER);
    CREATE TABLE worker_schedule (
        worker_id INTEGER, weekday INTEGER, is_working INTEGER,
        start_time TEXT, end_time TEXT
    );
    CREATE TABLE worker_unavailable_dates (worker_id INTEGER, unavailable_date TEXT);
    CREATE TABLE bookings (
        id INTEGER PRIMARY KEY, worker_id INTEGER, customer_id INTEGER, category_id INTEGER,
        scheduled_at TEXT, status TEXT, created_at TEXT, updated_at TEXT, pending_expires_at TEXT,
        estimated_duration_hours REAL DEFAULT 2, travel_buffer_minutes INTEGER DEFAULT 0,
        accepted_quotation_id INTEGER
    );
    CREATE TABLE booking_quotations (id INTEGER PRIMARY KEY, estimated_duration_minutes INTEGER);
");

$pdo->exec("INSERT INTO users VALUES (7, 'Synthetic worker', 'worker', 1, 1, '2025-01-01 00:00:00')");
$pdo->exec("INSERT INTO worker_profiles (id,user_id,hourly_rate,is_available,accepts_advance_booking,service_radius_km) VALUES (33, 7, 500, 1, 1, 10)");
$pdo->exec("INSERT INTO categories VALUES (4, 'Synthetic service', 1)");
$pdo->exec("INSERT INTO worker_services VALUES (33, 4)");
$schedule = $pdo->prepare("INSERT INTO worker_schedule VALUES (33, ?, 1, '08:00:00', '18:00:00')");
for ($weekday = 0; $weekday <= 6; $weekday++) {
    $schedule->execute([$weekday]);
}

$validator = new AppointmentValidator($pdo);
$scheduledAt = date('Y-m-d', strtotime('+3 days')) . ' 10:00:00';
$categoryOptions = ['category_id' => 4, 'customer_id' => 90];

checkPolicy(
    $validator->validateAppointment(7, $scheduledAt, $categoryOptions)['valid'],
    'A verified worker offering the requested service should pass the isolated baseline.'
);
checkPolicy(
    !$validator->validateAppointment(7, $scheduledAt, ['category_id' => 99])['valid'],
    'A worker who does not offer the requested active category must be rejected.'
);
checkPolicy(
    AppointmentValidator::isBookableByAvailability(false, true)
        && AppointmentValidator::isBookableByAvailability(true, false)
        && !AppointmentValidator::isBookableByAvailability(false, false)
        && AppointmentValidator::isBookableByAvailability(false, null),
    'Offline booking eligibility must honor advance-booking policy and legacy NULL defaults.'
);

$expiredAt = date('Y-m-d H:i:s', time() - 60);
$createdAt = date('Y-m-d H:i:s', time() - 90000);
$insertBooking = $pdo->prepare("
    INSERT INTO bookings (id, worker_id, customer_id, category_id, scheduled_at, status, created_at, updated_at, pending_expires_at)
    VALUES (?, 7, 90, 4, ?, 'pending', ?, ?, ?)
");
$insertBooking->execute([1, $scheduledAt, $createdAt, $createdAt, $expiredAt]);
checkPolicy(
    $validator->validateAppointment(7, $scheduledAt, $categoryOptions)['valid'],
    'A pending request whose explicit expiry has passed must not block the slot.'
);
$pdo->exec('DELETE FROM bookings WHERE id=1');
$pdo->prepare("
    INSERT INTO bookings (id, worker_id, customer_id, category_id, scheduled_at, status, created_at, updated_at)
    VALUES (4, 7, 90, 4, ?, 'pending', ?, ?)
")->execute([$scheduledAt, $createdAt, $createdAt]);
checkPolicy(
    $validator->validateAppointment(7, $scheduledAt, $categoryOptions)['valid'],
    'Legacy pending requests without an explicit deadline must retain the shared expiry fallback.'
);
$pdo->exec('DELETE FROM bookings WHERE id=4');

$futureExpiry = date('Y-m-d H:i:s', time() + 3600);
$insertBooking->execute([2, $scheduledAt, $createdAt, $createdAt, $futureExpiry]);
checkPolicy(
    !$validator->validateAppointment(7, $scheduledAt, $categoryOptions)['valid'],
    'A pending request with a future explicit expiry must reserve its interval.'
);
$pdo->exec('DELETE FROM bookings WHERE id=2');
$pdo->exec("INSERT INTO bookings (id, worker_id, customer_id, category_id, scheduled_at, status, created_at, updated_at) VALUES (3, 7, 91, 4, '$scheduledAt', 'accepted', '$createdAt', '$createdAt')");
checkPolicy(
    !$validator->validateAppointment(7, $scheduledAt, $categoryOptions)['valid'],
    'An accepted appointment must reserve its interval.'
);

$rating = WorkerRecommendationRanker::score(0.0, 0, 0.0, false, false, 0.4, 0.4, 0.2, 3.0, 3.5, 25.0);
checkPolicy(
    abs($rating['bayesian_rating'] - 3.5) < 0.00001 && abs($rating['rating_score'] - 0.7) < 0.00001,
    'An unrated worker must receive the configured Bayesian prior, not an artificial zero rating.'
);
$rankedScore = WorkerRecommendationRanker::score(4.5, 6, 5.0, true, false, 0.4, 0.4, 0.2, 3.0, 3.5, 25.0);
checkPolicy(
    abs($rankedScore['final_score'] - ((4.1666666667 / 5 * 0.4) + (0.8 * 0.4) + 0.2)) < 0.00001,
    'Recommendation scoring must preserve the rating, proximity, and availability weights.'
);
$lateSlot = date('Y-m-d', strtotime('+3 days')) . ' 17:00:00';
checkPolicy(
    !$validator->validateAppointment(7, $lateSlot, $categoryOptions)['valid'],
    'The full estimated appointment duration must fit inside the worker shift.'
);
$workers = [
    ['id' => 9, 'score' => 0.8, 'bayesian_rating' => 4.0, 'review_count' => 2, 'distance_km' => 1.0, 'hourly_rate' => 500],
    ['id' => 3, 'score' => 0.8, 'bayesian_rating' => 4.0, 'review_count' => 2, 'distance_km' => 1.0, 'hourly_rate' => 500],
];
WorkerRecommendationRanker::sort($workers, 'recommended');
checkPolicy(
    array_column($workers, 'id') === [3, 9],
    'Equal recommendation scores must use a deterministic worker-ID tie-break.'
);
WorkerRecommendationRanker::sort($workers, 'price_high');
checkPolicy(
    array_column($workers, 'id') === [3, 9],
    'Equal prices and scores must also use a deterministic worker-ID tie-break.'
);

echo "PASS: isolated SQLite scheduling, pending-expiry, eligibility, Bayesian-prior, and deterministic-ranking checks.\n";
