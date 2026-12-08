<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/ActiveJobPolicy.php';
require_once __DIR__ . '/../includes/classes/BookingCancellation.php';
require_once __DIR__ . '/../includes/classes/ArrivalPolicy.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteTravelService.php';
require_once __DIR__ . '/../includes/booking_errors.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    requireLogin(ROLE_CUSTOMER);
    $user = getCurrentUser();
    session_write_close();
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

    try {
        $pdo = getDB();
        $otherActive = ActiveJobPolicy::sql('other_booking', $pdo);
        $holdFields = BookingCancellation::trackingFields($pdo);
        $stmt = $pdo->prepare("
            SELECT b.id, b.customer_id, b.worker_id, b.status, b.booking_model, b.travel_started_at, b.travel_started_at_ms,
                   $holdFields, b.proposed_time, cu.is_active AS customer_active, wu.is_active AS worker_active,
                   wp.is_available AS worker_online, wu.is_verified AS worker_verified, wu.email_verified_at,
                   wl.booking_id AS fix_booking_id, wl.lat AS fix_lat, wl.lng AS fix_lng, wl.accuracy_m,
                   wl.fix_timestamp_ms, UNIX_TIMESTAMP(wl.updated_at) AS received_at_seconds,
                   EXISTS(SELECT 1 FROM bookings other_booking WHERE other_booking.worker_id=b.worker_id AND other_booking.id<>b.id AND $otherActive) AS other_active
            FROM bookings b
            JOIN users cu ON cu.id=b.customer_id
            JOIN users wu ON wu.id=b.worker_id
            JOIN worker_profiles wp ON wp.user_id=b.worker_id
            LEFT JOIN worker_locations wl ON wl.worker_id=b.worker_id AND wl.booking_id=b.id
            WHERE b.id=?
        ");
        $stmt->execute([(int)$bookingId]);
        $booking = $stmt->fetch();
    } catch (Throwable $exception) {
        bookingErrorResponse($exception, 'location');
        jsonResponse(['success'=>false,'state'=>'tracking_unavailable'], 503);
    }
    if (!$booking || (int)$booking['customer_id'] !== (int)$user['id']) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You are not authorized to track this booking.']);
        exit;
    }

    if ((bool)$booking['cancellation_hold']) {
        echo json_encode(['success'=>true,'state'=>'cancellation_hold']);
        exit;
    }
    if ((bool)$booking['release_unknown']) {
        jsonResponse(['success'=>false,'state'=>'tracking_unavailable'], 503);
    }
    $isSpecificDeparted = ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote'
        && SpecificQuoteTravelService::enabled($pdo)
        && SpecificQuoteTravelService::isDeparted($booking)
        && (bool)$booking['customer_active'] && (bool)$booking['worker_active'] && (bool)$booking['worker_verified'] && !empty($booking['email_verified_at'])
        && (int)$booking['other_active'] === 0;
    if ((($booking['booking_model'] ?? 'legacy_hourly') !== 'legacy_hourly' && !$isSpecificDeparted)
        || (($booking['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly' && !BookingCancellation::trackingEligible($booking))) {
        jsonResponse(['success'=>true,'state'=>'tracking_ended']);
    }

    // Booking state, current account state, occupancy and GPS provenance came from one snapshot.
    if ($booking['fix_booking_id'] === null || (int)$booking['fix_timestamp_ms'] <= (int)$booking['released_ms'] || (int)$booking['fix_timestamp_ms'] < (int)$booking['travel_started_at_ms']
        || (int)$booking['received_at_seconds'] < intdiv((int)$booking['travel_started_at_ms'], 1000)) {
        echo json_encode(['success' => true, 'state' => 'waiting_for_location']);
        exit;
    }

    $nowMs = (int)round(microtime(true) * 1000);
    $receivedMs = (int)$booking['received_at_seconds'] * 1000;
    $serverFresh = $receivedMs <= $nowMs && $nowMs - $receivedMs <= 60000;
    $fixFresh = $booking['fix_timestamp_ms'] !== null
        && (int)$booking['fix_timestamp_ms'] <= $nowMs
        && $nowMs - (int)$booking['fix_timestamp_ms'] <= 60000;
    $maxAccuracy = defined('MAX_ARRIVAL_ACCURACY_METERS') ? (float)MAX_ARRIVAL_ACCURACY_METERS : 50.0;
    $accuracyValid = $booking['accuracy_m'] !== null && is_finite((float)$booking['accuracy_m'])
        && (float)$booking['accuracy_m'] > 0 && (float)$booking['accuracy_m'] <= $maxAccuracy;
    $updatedAt = gmdate(DATE_ATOM, (int)$booking['received_at_seconds']);
    if (!$serverFresh || !$fixFresh || !$accuracyValid || !ArrivalPolicy::coordinates($booking['fix_lat'], $booking['fix_lng'])) {
        echo json_encode(['success'=>true, 'state'=>'stale', 'updated_at'=>$updatedAt, 'server_time_ms'=>$nowMs, 'worker_online'=>(bool)$booking['worker_online'], 'label'=>'Fresh location unavailable: the update is outdated or inaccurate. Waiting for a fresh update.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'state' => 'live',
        'booking_id' => (int)$booking['id'],
        'tracking_release_ms' => (int)$booking['released_ms'],
        'travel_started_at_ms' => (int)$booking['travel_started_at_ms'],
        'lat' => (float)$booking['fix_lat'],
        'lng' => (float)$booking['fix_lng'],
        'accuracy_m' => (float)$booking['accuracy_m'],
        'updated_at' => $updatedAt,
        'server_time_ms' => $nowMs,
        'received_at_ms' => $receivedMs,
        'fix_timestamp_ms' => (int)$booking['fix_timestamp_ms'],
        'valid_until_ms' => min($receivedMs, (int)$booking['fix_timestamp_ms']) + 60000,
        'worker_online' => (bool)$booking['worker_online'],
        'label' => 'Live',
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
session_write_close();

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
if ($bookingId <= 0) {
    http_response_code(422);
    echo json_encode(['success'=>false, 'stop_tracking'=>true, 'error'=>'Location sharing requires an authorized booking travel session. Online availability does not start GPS tracking.']);
    exit;
}
$sessionMs = $body['travel_started_at_ms'] ?? null;
if ($bookingId > 0 && ((!is_int($sessionMs) && !(is_string($sessionMs) && ctype_digit($sessionMs))) || (int)$sessionMs <= 0)) {
    http_response_code(422);
    echo json_encode(['success'=>false, 'stop_tracking'=>true, 'error'=>'Refresh this booking before sending location updates. A valid travel session is required.']);
    exit;
}
$stopTracking = false;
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
        $bookingStmt = $pdo->prepare('SELECT * FROM bookings WHERE id=? AND worker_id=? FOR UPDATE');
        $bookingStmt->execute([$bookingId, $workerId]);
        $booking = $bookingStmt->fetch() ?: null;
        if ($booking && ($booking['booking_model'] ?? 'legacy_hourly') !== 'legacy_hourly') {
            if (!SpecificQuoteTravelService::enabled($pdo) || !SpecificQuoteTravelService::isDeparted($booking)) {
                $stopTracking = true;
                require_once __DIR__ . '/../includes/booking_model.php';
                assertLegacyBookingModel($booking);
            }
        }
        if (!$booking || $booking['status'] !== 'accepted' || empty($booking['travel_started_at']) || empty($booking['travel_started_at_ms']) || !empty($booking['proposed_time']) || (int)$sessionMs !== (int)$booking['travel_started_at_ms'] || $fixTimestampMs < (int)$booking['travel_started_at_ms']) {
            $stopTracking = true;
            throw new RuntimeException('This booking is no longer eligible for travel tracking.');
        }
        if (BookingCancellation::activeCase($pdo, $booking, true)) {
            $stopTracking = true;
            throw new DomainException(BookingCancellation::HOLD, 409);
        }
        if ($fixTimestampMs <= BookingCancellation::releaseEpoch($pdo, $booking, true)) {
            throw new DomainException('The GPS fix became stale while waiting. Capture a fresh location and retry.');
        }
    }
    $account = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='worker' AND is_active=1 AND is_verified=1 AND email_verified_at IS NOT NULL LOCK IN SHARE MODE");
    $account->execute([$workerId]);
    if (!$account->fetchColumn()) { $stopTracking = true; throw new DomainException('An active, approved worker account is required for location updates.'); }
    $sessions = ActiveJobPolicy::sessions($pdo, $workerId, true);
    if (($booking !== null && !ActiveJobPolicy::canTrack($booking, $sessions)) || ($booking === null && count($sessions) > 0)) {
        $stopTracking = true;
        throw new DomainException('Another job is active or this travel session ended. Open the active booking explicitly to share its location.');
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
    if ((int)floor(microtime(true) * 1000) - $fixTimestampMs > 60000) {
        throw new DomainException('The GPS fix became stale while waiting. Capture a fresh location and retry.');
    }

    $pdo->prepare("
        INSERT INTO worker_locations (worker_id,booking_id,lat,lng,accuracy_m,fix_timestamp_ms)
        VALUES (?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id),lat=VALUES(lat),lng=VALUES(lng),accuracy_m=VALUES(accuracy_m),fix_timestamp_ms=VALUES(fix_timestamp_ms),updated_at=NOW()
    ")->execute([$workerId, $bookingId ?: null, $lat, $lng, $accuracy, $fixTimestampMs]);

    $pdo->commit();
    echo json_encode(['success' => true, 'location_updated' => true]);

} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failure = bookingErrorResponse($exception, 'location');
    http_response_code($failure['expected'] ? 409 : 500);
    echo json_encode(['success'=>false, 'stop_tracking'=>$stopTracking, 'error'=>$failure['message']]);
}
