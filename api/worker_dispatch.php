<?php
/**
 * Worker Dispatch Polling API
 * GET /api/worker_dispatch.php
 *
 * Called every ~4 seconds by active workers to check for pending dispatch bookings
 * within the 5-minute countdown window.
 */
require_once __DIR__ . '/../includes/auth.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

// Worker authentication check
requireLogin(ROLE_WORKER);

$currentUser = getCurrentUser();
$workerId = (int)$currentUser['id'];
$pdo = getDB();

// 5-minute window constant in seconds (300 seconds)
$dispatchWindowSec = 300;

try {
    // Query for earliest pending booking assigned to this worker
    $stmt = $pdo->prepare("
        SELECT b.id, b.customer_id, b.category_id, b.scheduled_at, b.address, b.lat, b.lng,
               b.total_price, wp.hourly_rate, b.notes, b.is_advance_booking, b.created_at, b.pending_expires_at,
               u.name AS customer_name, u.phone AS customer_phone,
               c.name AS service_name, c.icon AS service_icon
        FROM bookings b
        JOIN users u ON b.customer_id = u.id
        JOIN categories c ON b.category_id = c.id
        LEFT JOIN worker_profiles wp ON wp.user_id = b.worker_id
        WHERE b.worker_id = ? AND b.status = 'pending'
        ORDER BY b.created_at ASC
        LIMIT 1
    ");
    $stmt->execute([$workerId]);
    $booking = $stmt->fetch();

    if (!$booking) {
        echo json_encode([
            'success'     => true,
            'has_pending' => false,
            'booking'     => null,
        ]);
        exit;
    }

    $createdTs = strtotime($booking['created_at']);
    $now = time();
    $elapsed = max(0, $now - $createdTs);
    $remainingSeconds = max(0, $dispatchWindowSec - $elapsed);

    // If pending_expires_at is set, sync with it as well
    if (!empty($booking['pending_expires_at'])) {
        $pendingExpiryTs = strtotime($booking['pending_expires_at']);
        if ($pendingExpiryTs) {
            $remainingSeconds = min($remainingSeconds, max(0, $pendingExpiryTs - $now));
        }
    }

    // If remaining seconds expired, return no active pending dispatch
    if ($remainingSeconds <= 0) {
        echo json_encode([
            'success'     => true,
            'has_pending' => false,
            'booking'     => null,
            'expired_id'  => (int)$booking['id'],
        ]);
        exit;
    }

    $estimatedFee = (float)($booking['total_price'] ?? $booking['hourly_rate'] ?? 0.0);
    $scheduledTs = strtotime($booking['scheduled_at']);
    $isImmediate = empty($booking['is_advance_booking']) && ($scheduledTs <= $now + 7200);

    echo json_encode([
        'success'     => true,
        'has_pending' => true,
        'booking'     => [
            'id'                 => (int)$booking['id'],
            'customer_name'      => $booking['customer_name'],
            'customer_phone'     => $booking['customer_phone'] ?? '',
            'service_name'       => $booking['service_name'],
            'service_icon'       => $booking['service_icon'],
            'scheduled_time'     => $isImmediate ? 'Immediate Request' : date('M d, Y · g:i A', $scheduledTs),
            'scheduled_at'       => $booking['scheduled_at'],
            'is_advance_booking' => (bool)$booking['is_advance_booking'],
            'is_immediate'       => $isImmediate,
            'lat'                => $booking['lat'] !== null ? (float)$booking['lat'] : null,
            'lng'                => $booking['lng'] !== null ? (float)$booking['lng'] : null,
            'address'            => $booking['address'],
            'notes'              => $booking['notes'] ?? '',
            'estimated_fee'      => $estimatedFee,
            'remaining_seconds'  => $remainingSeconds,
        ]
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Failed to query worker dispatch: ' . $e->getMessage(),
    ]);
}
