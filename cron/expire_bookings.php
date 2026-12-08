<?php
/**
 * FixItPro — Booking Expiry Cron Job / Background Task
 *
 * Automatically cancels:
 * 1. Unanswered pending requests at their model-specific response SLA deadline.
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
if (PHP_SAPI === 'cli') {
    require_once __DIR__ . '/../includes/cancellation_maintenance.php';
    require_once __DIR__ . '/../includes/cancellation_schema.php';
    require_once __DIR__ . '/../includes/profile_uploads.php';
    require_once __DIR__ . '/../includes/phase5d_maintenance.php';
    $withSchema = static function (callable $stage): Closure {
        return static function (PDO $pdo) use ($stage): array {
            if (cancellationSchemaIsLegacy($pdo) && BookingCancellation::configuredVersion() === null) return ['status'=>'disabled'];
            return $stage($pdo);
        };
    };
    $result = runBookingCliStages($pdo, [
        'legacy'=>'runLazyBookingMaintenance',
        'escalation'=>$withSchema('escalateBookingCancellationCases'),
        'phase5d'=>'runPhase5DAutomation',
        'outbox'=>$withSchema('deliverBookingNotificationOutbox'),
        'abandoned_identity_uploads'=>static fn(PDO $pdo): array => ProfileUploadRecovery::cleanupAbandonedIdentityUploads($pdo),
    ]);
    echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($result['status'] === 'failed' ? 1 : 0);
}
try {
    $result = runLazyBookingMaintenance($pdo);
} catch (Throwable $exception) {
    logBookingMaintenanceFailure($exception, 'cron');
    $message = 'Booking maintenance could not finish. A later run can retry.';
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success'=>false, 'error'=>$message]);
    exit;
}
$elapsed = round((microtime(true) - $startTime) * 1000, 2);

$summary = sprintf("[%s] Booking maintenance %s in %sms.", date('Y-m-d H:i:s'), $result['status'], $elapsed);

header('Content-Type: application/json');
echo json_encode(['success'=>true,'summary'=>$summary,'data'=>$result,'ms'=>$elapsed]);
