<?php
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    requireLogin(ROLE_CUSTOMER);
    $user = getCurrentUser();
    if ($user['role'] !== ROLE_CUSTOMER) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Forbidden.']);
        exit;
    }
    $bookingId = filter_input(INPUT_GET, 'booking_id', FILTER_VALIDATE_INT);
    if (!$bookingId || $bookingId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid booking_id is required.']);
        exit;
    }

    $pdo = getDB();
    $stmt = $pdo->prepare("
        SELECT b.id, b.customer_id, b.worker_id, b.status, b.travel_started_at, b.travel_started_at_ms,
               b.proposed_time, cu.is_active AS customer_active, wu.is_active AS worker_active,
               wp.is_available AS worker_online
        FROM bookings b
        JOIN users cu ON cu.id=b.customer_id
        JOIN users wu ON wu.id=b.worker_id
        JOIN worker_profiles wp ON wp.user_id=b.worker_id
        WHERE b.id=?
    ");
    $stmt->execute([(int)$bookingId]);
    $booking = $stmt->fetch();
    if (!$booking || (int)$booking['customer_id'] !== (int)$user['id']) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You are not authorized to track this booking.']);
        exit;
    }

    $eligible = $booking['status'] === 'accepted'
        && !empty($booking['travel_started_at'])
        && !empty($booking['travel_started_at_ms'])
        && empty($booking['proposed_time'])
        && (bool)$booking['customer_active']
        && (bool)$booking['worker_active'];
    if (!$eligible) {
        echo json_encode(['success' => true, 'state' => 'tracking_ended']);
        exit;
    }

    $locationStmt = $pdo->prepare("
        SELECT wl.lat, wl.lng, wl.accuracy_m, wl.fix_timestamp_ms, wl.updated_at
        FROM worker_locations wl
        WHERE wl.worker_id=? AND wl.updated_at >= ? AND wl.fix_timestamp_ms >= ?
    ");
    $locationStmt->execute([(int)$booking['worker_id'], $booking['travel_started_at'], (int)$booking['travel_started_at_ms']]);
    $location = $locationStmt->fetch();
    if (!$location) {
        echo json_encode(['success' => true, 'state' => 'waiting_for_location']);
        exit;
    }

    $nowMs = (int)round(microtime(true) * 1000);
    $serverFresh = strtotime($location['updated_at']) >= time() - 60;
    $fixFresh = $location['fix_timestamp_ms'] !== null
        && (int)$location['fix_timestamp_ms'] <= $nowMs
        && $nowMs - (int)$location['fix_timestamp_ms'] <= 60000;
    $maxAccuracy = defined('MAX_ARRIVAL_ACCURACY_METERS') ? (float)MAX_ARRIVAL_ACCURACY_METERS : 50.0;
    $accuracyValid = $location['accuracy_m'] !== null
        && (float)$location['accuracy_m'] > 0
        && (float)$location['accuracy_m'] <= $maxAccuracy;

    echo json_encode([
        'success' => true,
        'state' => ($serverFresh && $fixFresh && $accuracyValid && (bool)$booking['worker_online']) ? 'live' : 'stale',
        'lat' => (float)$location['lat'],
        'lng' => (float)$location['lng'],
        'accuracy_m' => $location['accuracy_m'] === null ? null : (float)$location['accuracy_m'],
        'updated_at' => $location['updated_at'],
        'worker_online' => (bool)$booking['worker_online'],
        'label' => ($serverFresh && $fixFresh && $accuracyValid && (bool)$booking['worker_online']) ? 'Live' : 'Last known location',
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

requireLogin(ROLE_WORKER);
$user = getCurrentUser();
if ($user['role'] !== ROLE_WORKER) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Forbidden.']);
    exit;
}
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON request.']);
    exit;
}

$csrfToken = $body['csrf_token'] ?? null;
$sessionToken = $_SESSION['csrf_token'] ?? '';
if (!isValidCsrfToken($csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token.']);
    exit;
}

foreach (['lat', 'lng', 'accuracy', 'timestamp'] as $field) {
    if (!isset($body[$field]) || !is_numeric($body[$field]) || is_array($body[$field])) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'A valid GPS coordinate, accuracy, and fix timestamp are required.']);
        exit;
    }
}

$lat = (float)$body['lat'];
$lng = (float)$body['lng'];
$accuracy = (float)$body['accuracy'];
$fixTimestampMs = (int)$body['timestamp'];
$nowMs = (int)round(microtime(true) * 1000);
$maxAccuracy = defined('MAX_ARRIVAL_ACCURACY_METERS') ? (float)MAX_ARRIVAL_ACCURACY_METERS : 50.0;
if (!is_finite($lat) || !is_finite($lng) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180
    || !is_finite($accuracy) || $accuracy <= 0 || $accuracy > $maxAccuracy) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'GPS coordinates or accuracy are invalid. If GPS remains unavailable, request a manual arrival review.']);
    exit;
}
if ($fixTimestampMs <= 0 || $fixTimestampMs > $nowMs || $nowMs - $fixTimestampMs > 60000) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'This GPS fix is stale. Wait for a fresh location update and retry.']);
    exit;
}
if (!isWithinBacolodBoundary($lat, $lng)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Location is outside the Bacolod City operating area.']);
    exit;
}

$bookingId = 0;
if (isset($body['booking_id'])) {
    if (!is_int($body['booking_id']) && !(is_string($body['booking_id']) && ctype_digit($body['booking_id']))) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Invalid booking_id.']);
        exit;
    }
    $bookingId = (int)$body['booking_id'];
    if ($bookingId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Invalid booking_id.']);
        exit;
    }
}

$pdo = getDB();
$workerId = (int)$user['id'];
try {
    $pdo->beginTransaction();
    $profileLock = $pdo->prepare('SELECT is_available FROM worker_profiles WHERE user_id=? FOR UPDATE');
    $profileLock->execute([$workerId]);
    $available = $profileLock->fetchColumn();
    if ($available === false) {
        throw new RuntimeException('Worker profile not found.');
    }
    $booking = null;
    if ($bookingId > 0) {
        $bookingStmt = $pdo->prepare('SELECT id, status, travel_started_at, proposed_time, lat, lng FROM bookings WHERE id=? AND worker_id=? FOR UPDATE');
        $bookingStmt->execute([$bookingId, $workerId]);
        $booking = $bookingStmt->fetch() ?: null;
        if (!$booking || $booking['status'] !== 'accepted' || empty($booking['travel_started_at']) || !empty($booking['proposed_time'])) {
            throw new RuntimeException('This booking is no longer eligible for travel tracking.');
        }
    }
    if (!(bool)$available && $booking === null) {
        throw new RuntimeException('Go online before sending live GPS updates.');
    }

    $previousStmt = $pdo->prepare('SELECT fix_timestamp_ms FROM worker_locations WHERE worker_id=? FOR UPDATE');
    $previousStmt->execute([$workerId]);
    $previousFix = $previousStmt->fetchColumn();
    if ($previousFix !== false && $previousFix !== null && $fixTimestampMs <= (int)$previousFix) {
        throw new DomainException('This GPS fix is older than the last received fix. Wait for a new location update.');
    }

    $pdo->prepare("
        INSERT INTO worker_locations (worker_id,lat,lng,accuracy_m,fix_timestamp_ms)
        VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()
    ")->execute([$workerId, $lat, $lng, $accuracy, $fixTimestampMs]);
    $pdo->prepare('UPDATE worker_profiles SET lat=?,lng=? WHERE user_id=?')->execute([$lat, $lng, $workerId]);

    $pdo->commit();
    echo json_encode(['success' => true, 'location_updated' => true]);
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => $exception->getMessage()]);
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Worker location update failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not save this location. Please retry.']);
} catch (InvalidArgumentException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $exception->getMessage()]);
} catch (RuntimeException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => $exception->getMessage()]);
} catch (Exception $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Worker location update failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Could not save this location. Please retry.']);
}
