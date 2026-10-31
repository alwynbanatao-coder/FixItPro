<?php
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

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

$stmt = $pdo->prepare('SELECT id, customer_id, worker_id, status, travel_started_at, started_at, completed_at, requires_admin_review, updated_at FROM bookings WHERE id = ?');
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

echo json_encode([
    'success'               => true,
    'booking_id'            => (int)$booking['id'],
    'status'                => $booking['status'],
    'status_label'          => $statusLabel,
    'travel_started_at'     => $booking['travel_started_at'],
    'started_at'            => $booking['started_at'],
    'completed_at'          => $booking['completed_at'],
    'requires_admin_review' => (bool)$booking['requires_admin_review'],
    'updated_at'            => $booking['updated_at'],
]);
