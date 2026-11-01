<?php
require_once __DIR__ . '/classes/AppointmentValidator.php';

/** Shared, read-only queue. Filter eligibility before ordering; never limit before filtering. */
function getWorkerPendingRequests(PDO $pdo, int $workerId): array {
    $hours = (int)(defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24);
    $deadline = "COALESCE(b.pending_expires_at, LEAST(DATE_ADD(b.created_at, INTERVAL $hours HOUR), b.scheduled_at))";
    $stmt = $pdo->prepare("
        SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
               u.name AS customer_name, u.phone AS customer_phone,
               $deadline AS request_deadline
        FROM bookings b
        JOIN users u ON u.id=b.customer_id AND u.is_active=1
        JOIN categories c ON c.id=b.category_id AND c.is_active=1
        JOIN users w ON w.id=b.worker_id AND w.is_active=1 AND w.role='worker'
          AND w.is_verified=1 AND w.email_verified_at IS NOT NULL
        JOIN worker_profiles wp ON wp.user_id=w.id
        WHERE b.worker_id=? AND b.status='pending' AND $deadline > ?
        ORDER BY request_deadline ASC, b.id ASC
    ");
    $stmt->execute([$workerId, date('Y-m-d H:i:s')]);
    return array_values(array_filter($stmt->fetchAll(), static fn(array $b): bool => !AppointmentValidator::isPendingRequestExpired($b)));
}

function dispatchRequestData(array $booking, ?int $now = null): array {
    $now = $now ?? time();
    $deadline = AppointmentValidator::pendingRequestDeadline($booking);
    return [
        'id'=>(int)$booking['id'], 'customer_name'=>$booking['customer_name'],
        'customer_phone'=>$booking['customer_phone'] ?? '',
        'service_name'=>$booking['cat_name'], 'service_icon'=>$booking['cat_icon'],
        'scheduled_time'=>date('M d, Y · g:i A', strtotime($booking['scheduled_at'])),
        'scheduled_at'=>$booking['scheduled_at'], 'address'=>$booking['address'],
        'lat'=>$booking['lat'] === null ? null : (float)$booking['lat'],
        'lng'=>$booking['lng'] === null ? null : (float)$booking['lng'],
        'notes'=>$booking['notes'] ?? '', 'is_advance_booking'=>(bool)$booking['is_advance_booking'],
        'estimated_fee'=>(float)($booking['estimated_labor_cost'] ?? $booking['total_price'] ?? 0),
        'estimated_duration_hours'=>$booking['estimated_duration_hours'],
        'expires_at'=>$deadline === null ? null : date(DATE_ATOM, $deadline),
        'remaining_seconds'=>max(0, ($deadline ?? $now)-$now),
    ];
}

function renderWorkerRequestList(array $pendingBookings): string {
    ob_start();
    require __DIR__ . '/worker_request_list.php';
    return ob_get_clean();
}
