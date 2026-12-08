<?php
declare(strict_types=1);
/**
 * FixItPro — Chapter IV Evidence Runner (CLI only, isolated test DB only)
 * Executes real PHP application code against skilledworker_backupdb_test (port 3307),
 * captures full-precision outputs for Q2, Q4, Q6, Q8, Q9, Q11, Q16-Q19, Q21, Q23, Q27, Q32,
 * removes all synthetic rows in finally{}, and verifies 100% DB restoration via table row hashes.
 */
$ROOT = realpath(__DIR__ . '/../../../..');
require_once $ROOT . '/tests/test_guard.php';
if (session_status() === PHP_SESSION_NONE) {
    session_set_save_handler(fn() => true, fn() => true, fn() => '', fn() => true, fn() => true, fn() => 0);
}
$GLOBALS['FIXITPRO_TEST_MAIL_TRANSPORT'] = static function () {
    return true; // never send real SMTP
};

require_once $ROOT . '/includes/config.php';
require_once $ROOT . '/includes/db.php';
require_once $ROOT . '/includes/auth.php';
require_once $ROOT . '/includes/service_area.php';
require_once $ROOT . '/includes/classes/BookingPricing.php';
require_once $ROOT . '/includes/classes/WorkerRecommendationRanker.php';
require_once $ROOT . '/includes/classes/AppointmentValidator.php';
require_once $ROOT . '/includes/classes/ArrivalPolicy.php';
require_once $ROOT . '/includes/classes/WorkerSpecificServiceManagement.php';
require_once $ROOT . '/includes/classes/SpecificQuoteReviewService.php';
require_once $ROOT . '/includes/classes/SpecificQuoteTravelService.php';
require_once $ROOT . '/includes/classes/BookingCancellation.php';

$p = getDB();
if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307) {
    throw new RuntimeException('Isolation check failed: must connect to skilledworker_backupdb_test on port 3307.');
}
$p->exec("SET time_zone='+08:00'");
$m = new WorkerSpecificServiceManagement($p);
$outDir = __DIR__;
$tag = bin2hex(random_bytes(3));

function loginAs(int $id, string $role): void {
    $_SESSION = ['user_id' => $id, 'user_role' => $role];
}

function rowsHash(PDO $p): array {
    $out = [];
    foreach ($p->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $rows = $p->query("SELECT * FROM `$t`")->fetchAll();
        $h = array_map(fn($r) => hash('sha256', serialize($r)), $rows);
        sort($h);
        $out[$t] = hash('sha256', serialize($h));
    }
    ksort($out);
    return $out;
}

function mkUser(PDO $p, string $role, string $name, string $tag): int {
    $email = strtolower(preg_replace('/\W+/', '', $name)) . "-$tag-" . bin2hex(random_bytes(3)) . '@example.test';
    $p->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')
      ->execute([$name, $email, 'disabled', $role]);
    return (int)$p->lastInsertId();
}

function mkBooking(PDO $p, int $customer, int $worker, string $when, string $status, array $extra = []): int {
    $cols = ['customer_id' => $customer, 'worker_id' => $worker, 'category_id' => 1, 'booking_model' => 'legacy_hourly', 'scheduled_at' => $when, 'address' => 'Synthetic test address, Bacolod City', 'status' => $status] + $extra;
    $p->prepare('INSERT INTO bookings(' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
      ->execute(array_values($cols));
    return (int)$p->lastInsertId();
}

function mkReviews(PDO $p, int $customer, int $worker, array $ratings): void {
    foreach ($ratings as $i => $r) {
        $b = mkBooking($p, $customer, $worker, date('Y-m-d H:i:s', strtotime('-' . (30 + $i) . ' days')), 'completed');
        $p->prepare("INSERT INTO reviews(booking_id,customer_id,worker_id,reviewer_role,rating,is_hidden,is_published,published_at) VALUES (?,?,?,'customer',?,0,1,NOW())")
          ->execute([$b, $customer, $worker, $r]);
    }
}

function mkWorker(PDO $p, WorkerSpecificServiceManagement $m, array $svc, int $admin, int $customer, string $label, string $tag, array $o, array &$cleanupIds): array {
    $uid = mkUser($p, 'worker', "Synthetic Worker $label", $tag);
    $cleanupIds['users'][] = $uid;
    $p->prepare('INSERT INTO worker_profiles(user_id,hourly_rate,minimum_billable_hours,is_available,accepts_advance_booking,service_radius_km,service_lat,service_lng) VALUES (?,350,1.5,?,?,10,?,?)')
      ->execute([$uid, (int)($o['online'] ?? 1), (int)($o['advance'] ?? 1), $o['lat'], $o['lng']]);
    $wid = (int)$p->lastInsertId();
    $cleanupIds['workers'][] = $wid;
    for ($d = 0; $d < 7; $d++) {
        $p->prepare('INSERT INTO worker_schedule(worker_id,weekday,is_working,start_time,end_time) VALUES (?,?,?,?,?)')
          ->execute([$wid, $d, (int)($o['working'] ?? 1), $o['start'] ?? '08:00:00', $o['end'] ?? '18:00:00']);
    }
    $p->prepare("INSERT INTO worker_services(worker_id,category_id,status,hourly_rate) VALUES (?,?,'eligible',500)")->execute([$wid, (int)$svc['category_id']]);
    $p->prepare("INSERT INTO worker_certifications(worker_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,requires_expiry_date,issued_date,expiry_date) VALUES (?,'Synthetic reference evidence','synthetic:no-file','other_unclassified','approved',?,NOW(),1,CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
      ->execute([$wid, $admin]);
    $cert = (int)$p->lastInsertId();
    $input = [
        'starting_price' => number_format((float)$svc['reference_price_lower'], 2, '.', ''),
        'starting_price_unit' => (string)$svc['reference_price_unit'],
        'evidence_summary' => 'Synthetic documented relevant practical work and independent reference.',
        'credentials' => [$cert],
    ];
    loginAs($uid, 'worker');
    $m->submit($uid, (int)$svc['id'], $input);
    if (empty($o['leave_pending'])) {
        loginAs($admin, 'admin');
        $m->review($admin, $wid, (int)$svc['id'], 'approved', 'Synthetic Chapter IV evidence approval.', [$cert => 'Synthetic relevance note documenting practical evidence for this test fixture.']);
        loginAs($uid, 'worker');
        $m->activate($uid, (int)$svc['id'], true);
    }
    if (!empty($o['reviews'])) {
        mkReviews($p, $customer, $uid, $o['reviews']);
    }
    if (!empty($o['unverify'])) {
        $p->prepare('UPDATE users SET is_verified=0 WHERE id=?')->execute([$uid]);
    }
    if (!empty($o['expire_cert'])) {
        $p->prepare('UPDATE worker_certifications SET expiry_date=CURRENT_DATE - INTERVAL 1 DAY WHERE id=?')->execute([$cert]);
    }
    return ['label' => $label, 'uid' => $uid, 'wid' => $wid, 'cert' => $cert, 'lat' => $o['lat'], 'lng' => $o['lng'], 'ratings' => $o['reviews'] ?? []];
}

function runDss(array $get): array {
    $_GET = $get;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/api/dss.php';
    $lvl = ob_get_level();
    ob_start();
    include __DIR__ . '/../../../../api/dss.php';
    while (ob_get_level() > $lvl + 1) {
        ob_end_flush();
    }
    $raw = (string)ob_get_clean();
    $json = json_decode($raw, true);
    if (is_array($json)) {
        unset($json['bacolod_polygon']);
    }
    return ['json' => $json, 'scored' => $scored ?? [], 'raw_length' => strlen($raw)];
}

function pointInPolyIndependent(float $lat, float $lng, array $poly): bool {
    $wn = 0;
    $n = count($poly);
    for ($i = 0; $i < $n - 1; $i++) {
        [$y1, $x1] = $poly[$i];
        [$y2, $x2] = $poly[$i + 1];
        $isLeft = ($x2 - $x1) * ($lat - $y1) - ($lng - $x1) * ($y2 - $y1);
        if ($y1 <= $lat) {
            if ($y2 > $lat && $isLeft > 0) $wn++;
        } else {
            if ($y2 <= $lat && $isLeft < 0) $wn--;
        }
    }
    return $wn !== 0;
}

$R = ['meta' => [], 'fixtures' => [], 'errors' => []];
$cleanupIds = ['users' => [], 'workers' => []];
$before = rowsHash($p);
$dev = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=skilledworker_backupdb', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$dev->exec('SET TRANSACTION READ ONLY');
$dev->beginTransaction();
$devBefore = rowsHash($dev);
$dev->rollBack();

$svc = $p->query("SELECT * FROM service_catalog WHERE qualification_class='practical_experience' AND is_active=1 AND available_for_new_bookings=1 ORDER BY id LIMIT 1")->fetch();
if (!$svc) {
    throw new RuntimeException('No practical-experience service found in test catalog.');
}
$svcOriginal = $svc;

$R['meta'] = [
    'run_at' => date('c'),
    'php' => PHP_VERSION,
    'database' => 'skilledworker_backupdb_test',
    'port' => 3307,
    'git_head' => trim((string)shell_exec('git -C ' . escapeshellarg($ROOT) . ' rev-parse --short HEAD 2>&1')),
    'git_head_full' => trim((string)shell_exec('git -C ' . escapeshellarg($ROOT) . ' rev-parse HEAD 2>&1')),
    'specific_quote_enabled' => BookingPricing::specificQuoteEnabled($p),
    'service_used' => [
        'id' => (int)$svc['id'],
        'name' => $svc['name'],
        'category_id' => (int)$svc['category_id'],
        'qualification_class' => $svc['qualification_class'],
        'unit' => $svc['reference_price_unit'],
    ],
    'constants' => [
        'DSS_WEIGHT_RATING' => DSS_WEIGHT_RATING,
        'DSS_WEIGHT_PROXIMITY' => DSS_WEIGHT_PROXIMITY,
        'DSS_WEIGHT_AVAILABILITY' => DSS_WEIGHT_AVAILABILITY,
        'DSS_BAYESIAN_M' => DSS_BAYESIAN_M,
        'DSS_BAYESIAN_PRIOR' => DSS_BAYESIAN_PRIOR,
        'SHARED_GEOFENCE_RADIUS_METERS' => SHARED_GEOFENCE_RADIUS_METERS,
        'ARRIVAL_RADIUS_KM' => ARRIVAL_RADIUS_KM,
        'MAX_ARRIVAL_ACCURACY_METERS' => MAX_ARRIVAL_ACCURACY_METERS,
        'LOCATION_POLL_INTERVAL' => LOCATION_POLL_INTERVAL,
        'specific_quote_arrival_radius_m' => ArrivalPolicy::specificQuoteRadiusMeters(),
        'BOOKING_TRAVEL_BUFFER_MINUTES' => BOOKING_TRAVEL_BUFFER_MINUTES,
        'BOOKING_MAX_HORIZON_DAYS' => BOOKING_MAX_HORIZON_DAYS,
        'BOOKING_MIN_LEAD_HOURS' => BOOKING_MIN_LEAD_HOURS,
        'effective_travel_buffer_minutes' => BookingPricing::travelBufferMinutes(),
    ],
];

try {
    $admin = mkUser($p, 'admin', 'Synthetic Admin', $tag);
    $customer = mkUser($p, 'customer', 'Synthetic Customer', $tag);
    $cleanupIds['users'] = [$admin, $customer];
    $dest = [BACOLOD_LAT, BACOLOD_LNG];

    // 5 Primary Test Workers A–E (anonymized, Bacolod coordinates, varied review counts including v=0)
    $pins = [
        'A' => [10.6800, 122.9550],
        'B' => [10.6900, 122.9600],
        'C' => [10.6400, 122.9700],
        'D' => [10.6200, 122.9300],
        'E' => [10.6680, 123.0650],
    ];
    $ratingSets = [
        'A' => [],                                                          // v=0
        'B' => [5],                                                         // v=1, R=5.00
        'C' => [4, 4, 4],                                                   // v=3, R=4.00
        'D' => array_merge(array_fill(0, 5, 5), array_fill(0, 5, 4)),       // v=10, R=4.50
        'E' => array_merge(array_fill(0, 20, 3), array_fill(0, 5, 4)),      // v=25, R=3.20
    ];
    $W = [];
    foreach ($pins as $label => [$la, $lo]) {
        if (!isWithinBacolodBoundary($la, $lo)) {
            throw new RuntimeException("Worker $label pin outside boundary");
        }
        $W[$label] = mkWorker($p, $m, $svc, $admin, $customer, $label, $tag, ['lat' => $la, 'lng' => $lo, 'reviews' => $ratingSets[$label]], $cleanupIds);
    }
    // Tied-score pair G & H (identical ratings, pin, presence)
    foreach (['G', 'H'] as $label) {
        $W[$label] = mkWorker($p, $m, $svc, $admin, $customer, $label, $tag, ['lat' => 10.6700, 'lng' => 122.9600, 'reviews' => [4, 5, 4, 5, 4, 4]], $cleanupIds);
    }
    // Excluded workers F1–F4
    $ex = [
        'F1' => ['leave_pending' => true],
        'F2' => ['unverify' => true],
        'F3' => ['expire_cert' => true],
        'F4' => ['working' => 0],
    ];
    foreach ($ex as $label => $o) {
        $W[$label] = mkWorker($p, $m, $svc, $admin, $customer, $label, $tag, $o + ['lat' => 10.6720, 'lng' => 122.9520, 'reviews' => [5, 5, 5]], $cleanupIds);
    }
    $syntheticUserIds = array_map(fn($w) => $w['uid'], $W);
    $R['fixtures'] = array_map(fn($w) => ['label' => $w['label'], 'user_id' => $w['uid'], 'lat' => $w['lat'], 'lng' => $w['lng'], 'ratings' => $w['ratings']], array_values($W));

    // Q2 & Q4 — Bayesian rating adjustment
    $reviewFilter = SpecificQuoteReviewService::publishedWorkerReviewSql($p, 'r');
    $q2 = [];
    foreach (['A', 'B', 'C', 'D', 'E'] as $L) {
        $st = $p->prepare("SELECT COUNT(*) v, ROUND(AVG(r.rating),2) avg_rating, AVG(r.rating) avg_full FROM reviews r WHERE r.worker_id=? AND $reviewFilter");
        $st->execute([$W[$L]['uid']]);
        $row = $st->fetch();
        $v = (int)$row['v'];
        $Rr = $v > 0 ? (float)$row['avg_rating'] : 0.0;
        $c = WorkerRecommendationRanker::score($Rr, $v, 0.0, true, false, DSS_WEIGHT_RATING, DSS_WEIGHT_PROXIMITY, DSS_WEIGHT_AVAILABILITY, (float)DSS_BAYESIAN_M, (float)DSS_BAYESIAN_PRIOR, 25.0, false);
        $manualB = (($v * $Rr) + (3.0 * 3.5)) / ($v + 3.0);
        $q2[] = [
            'worker' => "Worker $L",
            'review_count_v' => $v,
            'average_rating_R' => $Rr,
            'bayesian_B_full' => $c['bayesian_rating'],
            'bayesian_B_display_2dp' => round($c['bayesian_rating'], 2),
            'rating_score_B_over_5' => $c['rating_score'],
            'weighted_rating_0_40' => $c['rating_score'] * DSS_WEIGHT_RATING,
            'manual_B' => $manualB,
            'abs_diff_B' => abs($c['bayesian_rating'] - $manualB),
        ];
    }
    $R['q2_q4'] = $q2;

    // Q6, Q8, Q9 — Haversine & Proximity
    $q6 = [];
    foreach (['A', 'B', 'C', 'D', 'E'] as $L) {
        $d1 = AppointmentValidator::haversine($dest[0], $dest[1], $W[$L]['lat'], $W[$L]['lng']);
        $d2 = bacolodDistanceKm($dest[0], $dest[1], $W[$L]['lat'], $W[$L]['lng']);
        $prox = WorkerRecommendationRanker::score(4.0, 3, $d1, true, false, .4, .4, .2, 3, 3.5, 25.0)['proximity_score'];
        $q6[] = [
            'worker' => "Worker $L",
            'lat' => $W[$L]['lat'],
            'lng' => $W[$L]['lng'],
            'distance_km_full' => $d1,
            'distance_km_bacolodDistanceKm' => $d2,
            'distance_km_2dp' => round($d1, 2),
            'proximity_H' => $prox,
            'inside_boundary' => isWithinBacolodBoundary($W[$L]['lat'], $W[$L]['lng']),
        ];
    }
    $far = [10.4167, 122.9208]; // La Carlota City (> 25 km, outside Bacolod)
    $dFar = AppointmentValidator::haversine($dest[0], $dest[1], $far[0], $far[1]);
    $sFar = WorkerRecommendationRanker::score(4.0, 3, $dFar, true, false, .4, .4, .2, 3, 3.5, 25.0);
    $q6[] = [
        'worker' => 'Formula-Only >25km (La Carlota, outside Bacolod)',
        'lat' => $far[0],
        'lng' => $far[1],
        'distance_km_full' => $dFar,
        'distance_km_2dp' => round($dFar, 2),
        'proximity_H' => $sFar['proximity_score'],
        'inside_boundary' => isWithinBacolodBoundary($far[0], $far[1]),
        'final_score_if_rating4_v3_online' => $sFar['final_score'],
    ];
    $R['q6_q8'] = ['destination' => ['lat' => $dest[0], 'lng' => $dest[1]], 'rows' => $q6];

    $poly = getBacolodBoundaryPolygon();
    $maxPair = 0.0;
    $maxFromDest = 0.0;
    $nPoly = count($poly);
    for ($i = 0; $i < $nPoly; $i++) {
        $maxFromDest = max($maxFromDest, bacolodDistanceKm($dest[0], $dest[1], $poly[$i][0], $poly[$i][1]));
        for ($j = $i + 1; $j < $nPoly; $j++) {
            $maxPair = max($maxPair, bacolodDistanceKm($poly[$i][0], $poly[$i][1], $poly[$j][0], $poly[$j][1]));
        }
    }
    $R['q9'] = [
        'boundary_vertices' => $nPoly,
        'max_vertex_to_vertex_km' => $maxPair,
        'max_dest_to_vertex_km' => $maxFromDest,
        'proximity_at_25km' => WorkerRecommendationRanker::score(4.0, 3, 25.0, true, false, .4, .4, .2, 3, 3.5, 25.0)['proximity_score'],
        'proximity_at_30km' => WorkerRecommendationRanker::score(4.0, 3, 30.0, true, false, .4, .4, .2, 3, 3.5, 25.0)['proximity_score'],
        'final_score_at_30km_rating4_v3_online' => WorkerRecommendationRanker::score(4.0, 3, 30.0, true, false, .4, .4, .2, 3, 3.5, 25.0)['final_score'],
    ];

    // Q11 — All 8 Availability Scenarios (using injected clock today 09:00 Asia/Manila)
    $todayStr = date('Y-m-d');
    $NOW = (new DateTimeImmutable("$todayStr 09:00:00", new DateTimeZone('Asia/Manila')))->getTimestamp();
    $tomorrow = date('Y-m-d', strtotime($todayStr . ' +1 day'));
    $plus3 = date('Y-m-d', strtotime($todayStr . ' +3 days'));
    $validator = new AppointmentValidator($p, static fn(): int => $NOW);
    $cat = (int)$svc['category_id'];
    $mk = function (string $L, array $o) use ($p, $m, $svc, $admin, $customer, $tag, &$W, &$cleanupIds) {
        $w = mkWorker($p, $m, $svc, $admin, $customer, $L, $tag, $o + ['lat' => 10.6720, 'lng' => 122.9520], $cleanupIds);
        $W[$L] = $w;
        return $w;
    };
    $S = [
        '1' => $mk('S1', ['online' => 1]),
        '2' => $mk('S2', ['online' => 1]),
        '3' => $mk('S3', ['online' => 0, 'advance' => 1]),
        '4' => $mk('S4', ['online' => 0, 'advance' => 1]),
        '5' => $mk('S5', ['online' => 1]),
        '6' => $mk('S6', ['online' => 1]),
        '7' => $mk('S7', ['online' => 1]),
        '8' => $mk('S8', ['online' => 1, 'start' => '09:00:00', 'end' => '17:00:00']),
    ];
    mkBooking($p, $customer, $S['2']['uid'], date('Y-m-d H:i:s', $NOW - 1800), 'in_progress', ['estimated_duration_hours' => 1]);
    mkBooking($p, $customer, $S['6']['uid'], "$tomorrow 10:00:00", 'accepted', ['estimated_duration_hours' => 2]);
    mkBooking($p, $customer, $S['7']['uid'], "$tomorrow 10:00:00", 'accepted', ['estimated_duration_hours' => 1, 'travel_buffer_minutes' => 30]);

    $isBusy = function (int $uid) use ($p): bool {
        $q = $p->prepare("SELECT EXISTS(SELECT 1 FROM bookings b WHERE b.worker_id=? AND b.status IN ('arrived','in_progress'))");
        $q->execute([$uid]);
        return (bool)$q->fetchColumn();
    };
    $scn = function (string $name, array $w, string $at, bool $future, array $extra = []) use ($validator, $cat, $isBusy, $p, $dest) {
        $opts = ['category_id' => $cat, 'estimated_duration_hours' => 1, 'lat' => $dest[0], 'lng' => $dest[1], 'for_slot_view' => true] + $extra;
        $v = $validator->validateAppointment($w['uid'], $at, $opts);
        $q = $p->prepare('SELECT is_available FROM worker_profiles WHERE user_id=?');
        $q->execute([$w['uid']]);
        $online = (bool)$q->fetchColumn();
        $sc = WorkerRecommendationRanker::score(4.0, 3, 1.0, $online, $isBusy($w['uid']), .4, .4, .2, 3, 3.5, 25.0, $future);
        return [
            'scenario' => $name,
            'requested_start' => $at,
            'is_online' => $online,
            'is_busy' => $isBusy($w['uid']),
            'future' => $future,
            'eligible' => $v['valid'],
            'reason' => $v['reason'],
            'availability_score' => $v['valid'] ? $sc['availability_score'] : 'N/A',
        ];
    };
    $R['q11_clock'] = date('c', $NOW);
    $R['q11'] = [
        $scn('Online and free today', $S['1'], "$todayStr 13:00:00", WorkerRecommendationRanker::isFutureAppointment($todayStr, $NOW)),
        $scn('Online but currently occupied', $S['2'], "$todayStr 13:00:00", false),
        $scn('Offline, same-day request', $S['3'], "$todayStr 13:00:00", false),
        $scn('Offline, accepts future booking', $S['4'], "$tomorrow 10:00:00", WorkerRecommendationRanker::isFutureAppointment($tomorrow, $NOW)),
        $scn('Feasible future appointment', $S['5'], "$plus3 10:00:00", WorkerRecommendationRanker::isFutureAppointment($plus3, $NOW)),
        $scn('Overlapping confirmed appointment', $S['6'], "$tomorrow 11:00:00", true),
        $scn('Insufficient travel buffer (30 min booking buffer)', $S['7'], "$tomorrow 11:00:00", true),
        $scn('Outside working hours (shift 09:00-17:00, req 17:30-18:30)', $S['8'], "$tomorrow 17:30:00", true),
    ];
    $R['q11_extra'] = [
        $scn('Same-day lead time < 1h (now 09:00, req 09:30)', $S['1'], "$todayStr 09:30:00", false),
        $scn('Same-day lead time > 1h (now 09:00, req 10:30)', $S['1'], "$todayStr 10:30:00", false),
        $scn('Travel buffer satisfied (req 11:30 after 10:00-11:00 + 30m)', $S['7'], "$tomorrow 11:30:00", true),
    ];

    // Q16, Q17, Q18, Q19 — Live api/dss.php recommendation scenario
    $future = date('Y-m-d', strtotime($todayStr . ' +3 days'));
    $buildTable = function (array $dssRun, array $W, array $labels) {
        $idx = [];
        foreach ($dssRun['scored'] as $i => $row) {
            $idx[(int)$row['id']] = ['rank_overall' => $i + 1, 'row' => $row];
        }
        $syntheticOrder = [];
        foreach ($dssRun['scored'] as $row) {
            foreach ($labels as $L) {
                if ((int)$row['id'] === $W[$L]['uid']) $syntheticOrder[] = $L;
            }
        }
        $table = [];
        foreach ($labels as $L) {
            $w = $W[$L];
            if (!isset($idx[$w['uid']])) {
                $table[] = ['worker' => "Worker $L", 'in_response' => false];
                continue;
            }
            $r = $idx[$w['uid']]['row'];
            $card = null;
            foreach (($dssRun['json']['workers'] ?? []) as $c) {
                if ((int)$c['id'] === $w['uid']) $card = $c;
            }
            $manual = WorkerRecommendationRanker::score((float)$r['avg_rating'], (int)$r['review_count'], (float)$r['distance_km'], (bool)$r['is_online'], (bool)$r['is_busy'], .4, .4, .2, 3, 3.5, 25.0, $dssRun['future']);
            $table[] = [
                'worker' => "Worker $L",
                'user_id' => $w['uid'],
                'rank_among_5' => array_search($L, $syntheticOrder, true) + 1,
                'rank_overall' => $idx[$w['uid']]['rank_overall'],
                'review_count' => (int)$r['review_count'],
                'avg_rating' => (float)$r['avg_rating'],
                'distance_km_full' => (float)$r['distance_km'],
                'bayesian_B_full' => (float)$r['bayesian_rating'],
                'rating_score_full' => $manual['rating_score'],
                'proximity_score_full' => $manual['proximity_score'],
                'availability_score_full' => $manual['availability_score'],
                'final_score_system_full' => (float)$r['score'],
                'final_score_manual_full' => $manual['final_score'],
                'abs_diff' => abs((float)$r['score'] - $manual['final_score']),
                'json_display' => $card ? [
                    'rating' => $card['rating'],
                    'bayesian_rating' => $card['bayesian_rating'],
                    'distance_km' => $card['distance_km'],
                    'score' => $card['score'],
                    'match_pct' => $card['score_breakdown']['match_pct'] ?? null,
                    'points' => $card['score_breakdown']['points'] ?? null,
                    'rating_explanation' => $card['score_breakdown']['rating_explanation'] ?? null,
                ] : null,
            ];
        }
        return $table;
    };

    $g1 = ['sort' => 'recommended', 'categories' => (string)$cat, 'date' => $future, 'slot' => '10:00', 'lat' => (string)$dest[0], 'lng' => (string)$dest[1]];
    $run1 = runDss($g1);
    $run1['future'] = WorkerRecommendationRanker::isFutureAppointment($future);
    $R['q16_future'] = [
        'request' => $g1,
        'service' => $R['meta']['service_used'],
        'total_workers_returned' => $run1['json']['count'] ?? null,
        'dss_weights' => $run1['json']['dss_weights'] ?? null,
        'workers_A_to_E' => $buildTable($run1, $W, ['A', 'B', 'C', 'D', 'E']),
        'tied_pair_G_H' => $buildTable($run1, $W, ['G', 'H']),
    ];

    $tg = array_values(array_filter($run1['scored'], fn($row) => in_array((int)$row['id'], [$W['G']['uid'], $W['H']['uid']], true)));
    $R['q17'] = [
        'G_id' => $W['G']['uid'],
        'H_id' => $W['H']['uid'],
        'scores_full' => array_map(fn($r) => (float)$r['score'], $tg),
        'strictly_equal' => count($tg) === 2 && $tg[0]['score'] === $tg[1]['score'],
        'order_in_response_ids' => array_map(fn($r) => (int)$r['id'], $tg),
    ];

    $exRes = [];
    foreach (['F1', 'F2', 'F3', 'F4'] as $L) {
        $w = $W[$L];
        $inResp = in_array($w['uid'], array_column($run1['scored'], 'id'), true);
        $reason = null;
        if (in_array($L, ['F1', 'F3'], true)) {
            $reason = $m->eligibility($w['wid'], (int)$svc['id'], true, $future);
        } elseif ($L === 'F4') {
            $reason = $validator->validateAppointment($w['uid'], "$future 10:00:00", ['category_id' => $cat, 'estimated_duration_hours' => 2, 'lat' => $dest[0], 'lng' => $dest[1], 'for_slot_view' => true]);
        } elseif ($L === 'F2') {
            $reason = ['eligible' => false, 'reason' => 'Excluded by SQL WHERE u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL (api/dss.php:203)'];
        }
        $exRes[$L] = ['in_dss_response' => $inResp, 'reason' => $reason];
    }
    $R['q19_excluded'] = $exRes;

    // Save compact exported JSON response for Q18
    $q18Export = [
        'request' => $g1,
        'count_synthetic_returned' => count($R['q16_future']['workers_A_to_E']) + count($R['q16_future']['tied_pair_G_H']),
        'dss_weights' => $run1['json']['dss_weights'] ?? null,
        'workers' => array_values(array_filter($run1['json']['workers'] ?? [], fn($c) => in_array((int)$c['id'], array_map(fn($k) => $W[$k]['uid'], ['A', 'B', 'C', 'D', 'E', 'G', 'H']), true))),
    ];
    file_put_contents($outDir . '/q18_dss_response_export.json', json_encode($q18Export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    // Q21 & Q23 — Geofencing coordinates
    $landFeat = json_decode((string)file_get_contents($ROOT . '/assets/data/bacolod-land.geojson'), true)['features'] ?? [];
    $landPolys = [];
    foreach ($landFeat as $ft) {
        $g = $ft['geometry'] ?? [];
        $rings = ($g['type'] ?? '') === 'Polygon' ? [$g['coordinates']] : (($g['type'] ?? '') === 'MultiPolygon' ? $g['coordinates'] : []);
        foreach ($rings as $pg) $landPolys[] = array_map(fn($pt) => [$pt[1], $pt[0]], $pg[0]);
    }
    $geoPts = [
        ['Inside Bacolod (1)', 'Bacolod Public Plaza', 10.6765, 122.9509, 'Accept'],
        ['Inside Bacolod (2)', 'Mandalagan, Bacolod', 10.7000, 122.9650, 'Accept'],
        ['Talisay City', 'Talisay City poblacion', 10.7440, 122.9670, 'Reject'],
        ['Murcia', 'Murcia poblacion', 10.6047, 123.0400, 'Reject'],
        ['Bago City', 'Bago City poblacion', 10.5333, 122.8333, 'Reject'],
    ];
    $geo = [];
    foreach ($geoPts as [$name, $desc, $la, $lo, $exp]) {
        $actual = isWithinBacolodBoundary($la, $lo);
        $geo[] = [
            'location' => $name,
            'description' => $desc,
            'lat' => $la,
            'lng' => $lo,
            'expected' => $exp,
            'actual_bool' => $actual,
            'status' => (($exp === 'Accept') === $actual) ? 'PASS' : 'FAIL',
        ];
    }
    $a = $poly[0];
    $b = $poly[1];
    $mid = [($a[0] + $b[0]) / 2, ($a[1] + $b[1]) / 2];
    $dx = $b[1] - $a[1];
    $dy = $b[0] - $a[0];
    $len = hypot($dx, $dy);
    $left = [$mid[0] + $dx / $len * 1e-6, $mid[1] - $dy / $len * 1e-6];
    $right = [$mid[0] - $dx / $len * 1e-6, $mid[1] + $dy / $len * 1e-6];
    foreach ([['Near city boundary (mapped edge midpoint)', $mid], ['Near city boundary (~0.1m inside)', $left], ['Near city boundary (~0.1m outside)', $right]] as [$name, $pt]) {
        $actual = isWithinBacolodBoundary($pt[0], $pt[1]);
        $indep = pointInPolyIndependent($pt[0], $pt[1], $poly);
        $geo[] = [
            'location' => $name,
            'lat' => $pt[0],
            'lng' => $pt[1],
            'expected' => str_contains($name, 'midpoint') ? 'Accept (edge inclusive)' : ($indep ? 'Accept' : 'Reject'),
            'actual_bool' => $actual,
            'independent_winding' => $indep,
            'status' => str_contains($name, 'midpoint') ? ($actual ? 'PASS' : 'FAIL') : (($actual === $indep) ? 'PASS' : 'DIFF'),
        ];
    }
    $ban = [10.6960, 122.9450];
    $inLand = false;
    foreach ($landPolys as $lp) {
        if (pointInPolyIndependent($ban[0], $ban[1], $lp)) { $inLand = true; break; }
    }
    $geo[] = [
        'location' => 'Banago shoreline (saved reference point)',
        'lat' => $ban[0],
        'lng' => $ban[1],
        'expected' => 'Verify (inside administrative polygon; offshore in simplified land display)',
        'actual_bool' => isWithinBacolodBoundary($ban[0], $ban[1]),
        'in_land_display_geojson' => $inLand,
        'status' => isWithinBacolodBoundary($ban[0], $ban[1]) ? 'ACCEPTED by booking boundary; offshore in bacolod-land.geojson' : 'REJECTED',
    ];
    $R['q21_q23'] = $geo;

    // Q27 — Arrival & Tracking Validation Conditions
    $nowMs = (int)round(microtime(true) * 1000);
    $bkMock = ['id' => 999001, 'worker_id' => 999002, 'destination_confirmed' => 1, 'lat' => $dest[0], 'lng' => $dest[1], 'travel_started_at_ms' => $nowMs - 300000];
    $mkFix = fn(float $mNorth, float $acc, int $ageMs) => [
        'booking_id' => 999001,
        'worker_id' => 999002,
        'lat' => $dest[0] + $mNorth / 111320.0,
        'lng' => $dest[1],
        'accuracy_m' => $acc,
        'fix_timestamp_ms' => $nowMs - $ageMs,
        'received_at_seconds' => intdiv($nowMs - $ageMs + 500, 1000),
    ];
    $tryEv = function (string $name, ?array $fix, float $radius) use ($bkMock, $nowMs, $dest) {
        $dist = $fix ? ArrivalPolicy::distance($dest[0], $dest[1], (float)$fix['lat'], (float)$fix['lng']) : null;
        try {
            $ev = ArrivalPolicy::gpsEvidence($bkMock, $fix, $nowMs, $radius);
            return ['condition' => $name, 'radius_m' => $radius, 'distance_m' => $dist, 'accuracy_m' => $fix['accuracy_m'] ?? null, 'age_ms' => $fix ? $nowMs - $fix['fix_timestamp_ms'] : null, 'result' => 'PERMITTED', 'evidence' => $ev];
        } catch (Throwable $e) {
            return ['condition' => $name, 'radius_m' => $radius, 'distance_m' => $dist, 'accuracy_m' => $fix['accuracy_m'] ?? null, 'age_ms' => $fix ? $nowMs - $fix['fix_timestamp_ms'] : null, 'result' => 'RESTRICTED/REJECTED', 'message' => $e->getMessage()];
        }
    };
    $rS = ArrivalPolicy::specificQuoteRadiusMeters();
    $rL = (float)SHARED_GEOFENCE_RADIUS_METERS;

    // Also test Conditions 6 (no customer authorization) & 7 (both confirm arrival -> status='arrived' stops tracking) directly via SpecificQuoteTravelService::isDeparted / BookingCancellation::trackingEligible
    $noAuthBooking = ['booking_model' => 'specific_quote', 'status' => 'accepted', 'travel_started_at' => null, 'travel_started_at_ms' => null, 'proposed_time' => null, 'customer_active' => 1, 'worker_active' => 1, 'worker_verified' => 1, 'email_verified_at' => date('Y-m-d H:i:s'), 'other_active' => 0];
    $arrivedBooking = ['booking_model' => 'specific_quote', 'status' => 'arrived', 'travel_started_at' => date('Y-m-d H:i:s'), 'travel_started_at_ms' => $nowMs - 60000, 'proposed_time' => null, 'customer_active' => 1, 'worker_active' => 1, 'worker_verified' => 1, 'email_verified_at' => date('Y-m-d H:i:s'), 'other_active' => 0];

    $R['q27'] = [
        $tryEv('1. Within radius, qualifying reading (10m, acc 15m, age 5s) [specific_quote 30m]', $mkFix(10, 15, 5000), $rS),
        $tryEv('1b. Same fix [legacy shared 100m]', $mkFix(10, 15, 5000), $rL),
        $tryEv('2. Outside radius (60m > 30m specific_quote; 150m > 100m legacy)', $mkFix(60, 15, 5000), $rS),
        $tryEv('2b. Outside legacy 100m radius (150m)', $mkFix(150, 15, 5000), $rL),
        $tryEv('3. Poor GPS accuracy (acc 80m > 50m)', $mkFix(10, 80, 5000), $rS),
        $tryEv('4. Stale GPS reading (age 90s > 60s)', $mkFix(10, 15, 90000), $rS),
        $tryEv('5. Permission denied / no GPS fix (fix=null)', null, $rS),
        [
            'condition' => '6. No customer authorization (travel_started_at_ms=null)',
            'result' => SpecificQuoteTravelService::isDeparted($noAuthBooking) ? 'ALLOWED (UNEXPECTED)' : 'BLOCKED (tracking_ended)',
            'isDeparted' => SpecificQuoteTravelService::isDeparted($noAuthBooking),
            'legacy_trackingEligible' => BookingCancellation::trackingEligible($noAuthBooking),
        ],
        [
            'condition' => '7. Both confirm arrival (status transitions to arrived)',
            'result' => SpecificQuoteTravelService::isDeparted($arrivedBooking) ? 'STILL TRACKING (UNEXPECTED)' : 'STOPPED (tracking_ended)',
            'isDeparted' => SpecificQuoteTravelService::isDeparted($arrivedBooking),
            'legacy_trackingEligible' => BookingCancellation::trackingEligible($arrivedBooking),
        ],
        [
            'condition' => '8. Browser suspended / phone locked (physical mobile test)',
            'result' => 'Not tested (physical device); code behavior verified in assets/js/worker_location.js:116-120 (visibilitychange pauses GPS)',
        ],
    ];
} catch (Throwable $e) {
    $R['errors'][] = ['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()];
} finally {
    try {
        if ($p->inTransaction()) $p->rollBack();
        $p->beginTransaction();
        $uids = array_values(array_unique($cleanupIds['users']));
        $wids = array_values(array_unique($cleanupIds['workers']));
        $in = fn(array $a) => $a ? implode(',', array_map('intval', $a)) : '0';
        $p->exec("DELETE FROM reviews WHERE worker_id IN ({$in($uids)}) OR customer_id IN ({$in($uids)})");
        $bk = $p->query("SELECT id FROM bookings WHERE worker_id IN ({$in($uids)}) OR customer_id IN ({$in($uids)})")->fetchAll(PDO::FETCH_COLUMN);
        if ($bk) {
            foreach (['booking_status_history', 'booking_policy_acknowledgments'] as $t) {
                try { $p->exec("DELETE FROM `$t` WHERE booking_id IN ({$in($bk)})"); } catch (Throwable $ignored) {}
            }
        }
        $p->exec("DELETE FROM bookings WHERE worker_id IN ({$in($uids)}) OR customer_id IN ({$in($uids)})");
        $p->exec("DELETE FROM worker_locations WHERE worker_id IN ({$in($uids)})");
        $p->exec("DELETE FROM worker_specific_service_credentials WHERE worker_id IN ({$in($wids)})");
        $p->exec("DELETE FROM worker_specific_services WHERE worker_id IN ({$in($wids)})");
        $p->exec("DELETE FROM worker_certifications WHERE worker_id IN ({$in($wids)})");
        $p->exec("DELETE FROM worker_services WHERE worker_id IN ({$in($wids)})");
        $p->exec("DELETE FROM worker_schedule WHERE worker_id IN ({$in($wids)})");
        $p->exec("DELETE FROM worker_profiles WHERE id IN ({$in($wids)})");
        $p->exec("DELETE FROM notifications WHERE user_id IN ({$in($uids)})");
        $p->exec("DELETE FROM admin_audit_log WHERE admin_id IN ({$in($uids)})");
        $p->exec("DELETE FROM users WHERE id IN ({$in($uids)})");
        $cols = array_keys($svcOriginal);
        $set = implode(',', array_map(fn($c) => "`$c`=?", $cols));
        $p->prepare("UPDATE service_catalog SET $set WHERE id=?")->execute(array_merge(array_values($svcOriginal), [(int)$svcOriginal['id']]));
        $p->commit();
    } catch (Throwable $e) {
        $R['errors'][] = ['cleanup' => $e->getMessage()];
        if ($p->inTransaction()) $p->rollBack();
    }
    $after = rowsHash($p);
    $diff = array_keys(array_filter($after, fn($h, $t) => ($before[$t] ?? null) !== $h, ARRAY_FILTER_USE_BOTH));
    $dev->exec('SET TRANSACTION READ ONLY');
    $dev->beginTransaction();
    $devAfter = rowsHash($dev);
    $dev->rollBack();
    $R['restoration'] = [
        'test_db_identical_after_cleanup' => $diff === [],
        'tables_differing' => $diff,
        'development_db_unchanged' => $devAfter === $devBefore,
        'tables_checked' => count($before),
    ];
}

file_put_contents($outDir . '/evidence.json', json_encode($R, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
echo json_encode(['written' => $outDir . '/evidence.json', 'errors' => $R['errors'], 'restoration' => $R['restoration']], JSON_PRETTY_PRINT), "\n";
