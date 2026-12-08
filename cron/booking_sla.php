<?php
if (PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/../includes/auth.php';
    requireLogin(ROLE_ADMIN);
    $admin = getCurrentUser();
    if (!$admin || $admin['role'] !== ROLE_ADMIN) {
        http_response_code(403);
        exit('Forbidden.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit('Method Not Allowed.');
    }
    verifyCsrf();
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/BookingStateMachine.php';
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';

$dryRun = false;
if (PHP_SAPI === 'cli') {
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument !== '--dry-run' || $dryRun) {
            fwrite(STDERR, "Usage: php cron/booking_sla.php [--dry-run]\n");
            exit(2);
        }
        $dryRun = true;
    }
}

function findBookingSlaCandidates(PDO $pdo): array {
    $specificRequestsEnabled = QuotationRequestService::enabled($pdo);
    $specificClause = $specificRequestsEnabled
        ? " OR (b.status='quotation_pending' AND b.booking_model='specific_quote'
                AND NOT EXISTS (SELECT 1 FROM booking_quotations q WHERE q.booking_id=b.id))"
        : '';
    $query = $pdo->query("
        SELECT b.id,b.status,b.booking_model,b.created_at,b.scheduled_at,b.pending_expires_at
        FROM bookings b
        WHERE ((b.status='pending' AND b.booking_model='legacy_hourly'){$specificClause})
          AND (
            b.created_at <= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
            OR b.scheduled_at <= DATE_ADD(NOW(), INTERVAL 2 HOUR)
            OR (b.pending_expires_at IS NOT NULL AND b.pending_expires_at <= NOW())
          )
        ORDER BY b.id
    ");
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function runBookingSla(PDO $pdo, bool $dryRun = false): int {
    $candidates = findBookingSlaCandidates($pdo);
    $processed = 0;
    if ($dryRun) {
        foreach ($candidates as $booking) {
            if (AppointmentValidator::isPendingSlaExpired($booking)) ++$processed;
        }
        return $processed;
    }

    $legacyMachine = new BookingStateMachine($pdo, 0, 'system');
    $quotationService = new QuotationRequestService($pdo);
    foreach ($candidates as $booking) {
        if (!AppointmentValidator::isPendingSlaExpired($booking)) continue;
        if ($booking['status'] === 'pending' && ($booking['booking_model'] ?? 'legacy_hourly') === 'legacy_hourly') {
            try {
                $legacyMachine->transition((int)$booking['id'], 'expire_pending');
                ++$processed;
            } catch (BookingStateMachineException $exception) {
                if ($exception->httpStatus !== 409) throw $exception;
            }
            continue;
        }
        if ($booking['status'] === 'quotation_pending'
            && ($booking['booking_model'] ?? '') === 'specific_quote'
            && $quotationService->expireUnansweredRequest((int)$booking['id'])) {
            ++$processed;
        }
    }
    return $processed;
}

try {
    $processed = runBookingSla(getDB(), $dryRun);
    if (PHP_SAPI === 'cli') {
        echo $dryRun
            ? "Would process {$processed} stale bookings (dry run)." . PHP_EOL
            : "Processed {$processed} stale bookings." . PHP_EOL;
        exit(0);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'processed' => $processed]);
} catch (Throwable $exception) {
    error_log('Booking SLA job failed; exception=' . get_class($exception) . '; line=' . $exception->getLine());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Booking SLA job failed.\n");
        exit(1);
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Booking SLA job could not finish.']);
}
