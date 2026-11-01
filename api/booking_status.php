<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/TravelEligibility.php';
require_once __DIR__ . '/../includes/classes/ActiveJobPolicy.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

requireLogin();

$bookingId = (int)($_GET['id'] ?? ($_POST['id'] ?? 0));
if (!$bookingId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Booking ID is required.']);
    exit;
}

$pdo = getDB();
$currentUser = getCurrentUser();
$userId = (int)$currentUser['id'];
$role = (string)$currentUser['role'];

$stmt = $pdo->prepare('SELECT id, customer_id, worker_id, status, scheduled_at, proposed_time, travel_started_at, travel_started_at_ms, started_at, completed_at, requires_admin_review, updated_at FROM bookings WHERE id = ?');
$stmt->execute([$bookingId]);
$booking = $stmt->fetch();

if (!$booking) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Booking not found.']);
    exit;
}

// Authorization check: customer, worker, or admin
$isAdmin = ($role === 'admin' || (defined('ROLE_ADMIN') && $role === ROLE_ADMIN));
if (!$isAdmin && (int)$booking['customer_id'] !== $userId && (int)$booking['worker_id'] !== $userId) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied.']);
    exit;
}

$statusLabel = ucwords(str_replace('_', ' ', (string)$booking['status']));
if ($booking['status'] === 'reschedule_requested') {
    $statusLabel = 'Reschedule Proposed';
}
$arrivalStmt = $pdo->prepare('SELECT id,status FROM booking_arrival_requests WHERE booking_id=? ORDER BY id DESC LIMIT 1');
$arrivalStmt->execute([$bookingId]);
$arrivalRequest = $arrivalStmt->fetch();

echo json_encode([
    'success'               => true,
    'arrival_request_state' => $arrivalRequest ? $arrivalRequest['id'] . ':' . $arrivalRequest['status'] : '',
    'travel_can_start' => $role === ROLE_WORKER ? (ActiveJobPolicy::travelEligibility($pdo, $booking)['can_start'] && (bool)$currentUser['is_verified'] && !empty($currentUser['email_verified_at'])) : null,
    'tracking_eligible' => $role === ROLE_WORKER ? ActiveJobPolicy::canTrack($booking, ActiveJobPolicy::sessions($pdo, (int)$booking['worker_id'])) : null,
    'travel_started_at_ms' => $booking['travel_started_at_ms'] === null ? null : (int)$booking['travel_started_at_ms'],
    'booking_id'            => (int)$booking['id'],
    'status'                => $booking['status'],
    'status_label'          => $statusLabel,
    'travel_started_at'     => $booking['travel_started_at'],
    'started_at'            => $booking['started_at'],
    'completed_at'          => $booking['completed_at'],
    'requires_admin_review' => (bool)$booking['requires_admin_review'],
    'updated_at'            => $booking['updated_at'],
]);
