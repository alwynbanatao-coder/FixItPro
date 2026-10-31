<?php
/**
 * FixItPro — Booking Expiry Cron Job / Background Task
 *
 * Automatically cancels:
 * 1. Unanswered pending booking requests older than 24 hours or past scheduled appointment time.
 * 2. Unanswered reschedule proposals at their explicit deadline, never later than the original appointment.
 *
 * Records status transitions to booking_status_history with actor 'system'
 * and delivers deduplicated notifications to participants.
 * Safe and idempotent for recurring cron or manual execution.
 */

if (php_sapi_name() !== 'cli') {
    require_once __DIR__ . '/../includes/auth.php';
    requireLogin(ROLE_ADMIN);
    $admin = getCurrentUser();
    if (!$admin || $admin['role'] !== ROLE_ADMIN) {
        http_response_code(403);
        die('Forbidden: CLI or active administrator only.');
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        die('Method Not Allowed.');
    }
    verifyCsrf();
} else {
    require_once __DIR__ . '/../includes/config.php';
    require_once __DIR__ . '/../includes/db.php';
}

require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/booking_maintenance.php';

$pdo = getDB();

$startTime = microtime(true);
$result = runLazyBookingMaintenance($pdo);
$elapsed = round((microtime(true) - $startTime) * 1000, 2);

$summary = sprintf("[%s] Booking maintenance %s in %sms.", date('Y-m-d H:i:s'), $result['status'], $elapsed);

if (php_sapi_name() === 'cli') {
    echo $summary . PHP_EOL;
    echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
} else {
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'summary' => $summary,
        'data'    => $result,
        'ms'      => $elapsed
    ]);
}
