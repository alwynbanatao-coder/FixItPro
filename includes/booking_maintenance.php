<?php
require_once __DIR__ . '/classes/BookingService.php';

const BOOKING_MAINTENANCE_JOB_KEY = 'booking_maintenance';
const BOOKING_MAINTENANCE_LOCK_NAME = 'fixitpro_booking_maintenance';
const BOOKING_MAINTENANCE_INTERVAL_SECONDS = 300;

function cleanupExpiredWorkerLocations(PDO $pdo): int {
    $stmt = $pdo->prepare("
        DELETE wl
        FROM worker_locations wl
        WHERE wl.updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)
          AND NOT EXISTS (
              SELECT 1
              FROM bookings active_booking
              JOIN users active_customer ON active_customer.id=active_booking.customer_id
              JOIN users active_worker ON active_worker.id=active_booking.worker_id
              WHERE active_booking.worker_id=wl.worker_id
                AND active_booking.status='accepted'
                AND active_booking.travel_started_at IS NOT NULL
                AND active_booking.proposed_time IS NULL
                AND active_customer.is_active=1
                AND active_worker.is_active=1
          )
          AND NOT EXISTS (
              SELECT 1
              FROM bookings ended_booking
              JOIN booking_status_history ended_event
                ON ended_event.booking_id=ended_booking.id
              WHERE ended_booking.worker_id=wl.worker_id
                AND ended_event.from_status='accepted'
                AND ended_event.to_status IN (
                    'arrived','in_progress','cancelled','reschedule_requested',
                    'completed','declined','overdue','expired'
                )
                AND ended_event.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
          )
          AND NOT EXISTS (
              SELECT 1
              FROM users suspended_worker
              WHERE suspended_worker.id=wl.worker_id
                AND suspended_worker.is_active=0
                AND suspended_worker.updated_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
          )
          AND NOT EXISTS (
              SELECT 1
              FROM bookings suspended_booking
              JOIN users suspended_customer ON suspended_customer.id=suspended_booking.customer_id
              WHERE suspended_booking.worker_id=wl.worker_id
                AND suspended_customer.is_active=0
                AND suspended_customer.updated_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
          )
    ");
    $stmt->execute();
    return $stmt->rowCount();
}

function runBookingWatchdog(PDO $pdo): array {
    $acceptedStmt = $pdo->query("
        SELECT b.id, b.customer_id, b.worker_id
        FROM bookings b
        WHERE b.status='accepted'
          AND b.scheduled_at <= DATE_SUB(NOW(), INTERVAL 2 HOUR)
          AND b.arrival_method IS NULL
          AND b.arrival_verified_at IS NULL
          AND NOT EXISTS (
              SELECT 1 FROM booking_arrival_requests ar
              WHERE ar.booking_id=b.id AND ar.status='approved'
          )
    ");
    $accepted = $acceptedStmt->fetchAll(PDO::FETCH_ASSOC);

    $inProgressStmt = $pdo->query("
        SELECT id, customer_id, worker_id
        FROM bookings
        WHERE status='in_progress'
          AND started_at IS NOT NULL
          AND started_at < DATE_SUB(NOW(), INTERVAL 8 HOUR)
    ");
    $inProgress = $inProgressStmt->fetchAll(PDO::FETCH_ASSOC);

    $admins = $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
    $notify = $pdo->prepare("
        INSERT IGNORE INTO notifications (user_id,title,message,type,dedupe_key)
        VALUES (?, ?, ?, 'booking', ?)
    ");
    foreach ($accepted as $booking) {
        foreach ($admins as $adminId) {
            $notify->execute([
                (int)$adminId,
                'Accepted booking needs attention',
                'Booking #' . (int)$booking['id'] . ' is over two hours past its scheduled time. Status is still accepted and no arrival is recorded.',
                'watchdog:booking:' . (int)$booking['id'] . ':accepted-no-arrival-2h:admin:' . (int)$adminId,
            ]);
        }
    }
    foreach ($inProgress as $booking) {
        foreach ($admins as $adminId) {
            $notify->execute([
                (int)$adminId,
                'Long-running booking needs attention',
                'Booking #' . (int)$booking['id'] . ' has remained in progress for over eight hours.',
                'watchdog:booking:' . (int)$booking['id'] . ':in-progress-over-8h:admin:' . (int)$adminId,
            ]);
        }
    }

    $deletedLocations = cleanupExpiredWorkerLocations($pdo);
    return [
        'accepted_no_arrival' => count($accepted),
        'in_progress_over_8h' => count($inProgress),
        'deleted_stale_worker_locations' => $deletedLocations,
    ];
}

function runLazyBookingMaintenance(PDO $pdo): array {
    $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lockStmt->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
    if ((int)$lockStmt->fetchColumn() !== 1) {
        return ['status' => 'locked'];
    }

    try {
        $pdo->prepare('INSERT IGNORE INTO system_jobs (job_key) VALUES (?)')
            ->execute([BOOKING_MAINTENANCE_JOB_KEY]);
        $pdo->beginTransaction();
        $jobStmt = $pdo->prepare("
            SELECT last_run_at, last_run_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE) AS ran_recently
            FROM system_jobs WHERE job_key=? FOR UPDATE
        ");
        $jobStmt->execute([BOOKING_MAINTENANCE_JOB_KEY]);
        $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if ($job && (int)$job['ran_recently'] === 1) {
            $pdo->commit();
            return ['status' => 'interval'];
        }

        $pdo->prepare('UPDATE system_jobs SET last_run_at=NOW(), lock_token=NULL, locked_until=NULL WHERE job_key=?')
            ->execute([BOOKING_MAINTENANCE_JOB_KEY]);
        $pdo->commit();

        $expiry = (new BookingService($pdo, 0, 'system'))->expireStaleBookings();
        $watchdog = runBookingWatchdog($pdo);
        return ['status' => 'ran', 'expiry' => $expiry, 'watchdog' => $watchdog];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    } finally {
        $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $releaseStmt->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
    }
}

function runNotificationPollMaintenance(PDO $pdo, ?callable $maintenanceRunner = null): bool {
    try {
        if ($maintenanceRunner !== null) {
            $maintenanceRunner($pdo);
        } else {
            runLazyBookingMaintenance($pdo);
        }
        return true;
    } catch (Throwable $exception) {
        error_log('Lazy booking maintenance failed during notification polling: ' . $exception->getMessage());
        return false;
    }
}
