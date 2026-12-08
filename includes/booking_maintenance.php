<?php
require_once __DIR__ . '/classes/BookingService.php';

const BOOKING_MAINTENANCE_JOB_KEY = 'booking_maintenance';
const BOOKING_MAINTENANCE_LOCK_NAME = 'fixitpro_booking_maintenance';
const BOOKING_MAINTENANCE_INTERVAL_SECONDS = 300;

function cleanupExpiredWorkerLocations(PDO $pdo): int {
    $workerIds = $pdo->query("SELECT worker_id FROM worker_locations
        WHERE updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY worker_id")->fetchAll(PDO::FETCH_COLUMN);
    if (!$workerIds) return 0;

    $lockProfile = $pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
    $lockFix = $pdo->prepare('SELECT lat,lng FROM worker_locations WHERE worker_id=? FOR UPDATE');
    $deleteFix = $pdo->prepare("
        DELETE wl
        FROM worker_locations wl
        WHERE wl.worker_id=?
          AND wl.updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)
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
                    'completed','declined','overdue'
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
    // Older GPS writers mirrored the same fix here. A matching expired fix
    // identifies a legacy copy without guessing the purpose of orphaned values.
    $clearMirror = $pdo->prepare('UPDATE worker_profiles SET lat=NULL,lng=NULL
        WHERE user_id=? AND lat=? AND lng=?');
    $deletedLocations = 0;
    foreach ($workerIds as $workerId) {
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) $pdo->beginTransaction();
        try {
            // The GPS writer also locks the profile before the location.
            $lockProfile->execute([$workerId]);
            $lockProfile->closeCursor();
            $lockFix->execute([$workerId]);
            $fix = $lockFix->fetch(PDO::FETCH_ASSOC);
            $lockFix->closeCursor();
            $deleteFix->execute([$workerId]);
            if ($deleteFix->rowCount() === 1) {
                $clearMirror->execute([$workerId, $fix['lat'], $fix['lng']]);
                ++$deletedLocations;
            }
            if ($ownsTransaction) $pdo->commit();
        } catch (Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    return $deletedLocations;
}

/** One row per booking. A booking can have more than one reason for attention. */
function findBookingsNeedingAttention(PDO $pdo): array {
    return $pdo->query("
        SELECT attention.*
        FROM (
            SELECT b.id, b.scheduled_at, b.status, " . BookingPricing::serviceScopeSql('b', 'c') . " AS service_name,
                   customer.name AS customer_name, worker.name AS worker_name,
                   (b.status='accepted'
                    AND b.scheduled_at <= DATE_SUB(NOW(), INTERVAL 2 HOUR)
                    AND b.arrival_method IS NULL AND b.arrival_verified_at IS NULL
                    AND NOT EXISTS (
                        SELECT 1 FROM booking_arrival_requests ar
                        WHERE ar.booking_id=b.id AND ar.status IN ('approved', 'pending')
                    )) AS accepted_no_arrival,
                   (SELECT COUNT(*) FROM booking_arrival_requests ar
                    WHERE ar.booking_id=b.id AND ar.status='pending'
                      AND b.status IN ('accepted', 'arrived')
                      AND ar.requested_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)
                   ) AS pending_arrival_requests,
                   (b.status='arrived' AND b.arrival_verified_at IS NOT NULL
                    AND b.arrival_verified_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)) AS stalled_arrived_bookings,
                   (b.status='in_progress' AND b.started_at IS NOT NULL
                    AND b.started_at < DATE_SUB(NOW(), INTERVAL 8 HOUR)) AS in_progress_over_8h
            FROM bookings b
            LEFT JOIN categories c ON c.id=b.category_id
            JOIN users customer ON customer.id=b.customer_id
            JOIN users worker ON worker.id=b.worker_id
            WHERE b.booking_model = 'legacy_hourly'
              AND b.status IN ('accepted', 'arrived', 'in_progress')
        ) attention
        WHERE accepted_no_arrival OR pending_arrival_requests OR stalled_arrived_bookings OR in_progress_over_8h
        ORDER BY scheduled_at, id
    ")->fetchAll(PDO::FETCH_ASSOC);
}

function runBookingWatchdog(PDO $pdo): array {
    $reasons = [
        'accepted_no_arrival' => ['accepted-no-arrival-2h', 'Accepted booking needs attention', 'is over two hours past its scheduled time with no arrival recorded.'],
        'pending_arrival_requests' => ['pending-arrival-request-2h', 'Manual arrival request needs attention', 'has an unresolved manual arrival request older than two hours.'],
        'stalled_arrived_bookings' => ['arrived-not-started-2h', 'Arrived booking needs attention', 'has been marked arrived for over two hours without service starting.'],
        'in_progress_over_8h' => ['in-progress-over-8h', 'Long-running booking needs attention', 'has remained in progress for over eight hours.'],
    ];
    $counts = array_fill_keys(array_keys($reasons), 0);
    $admins = $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
    $notify = $pdo->prepare("
        INSERT INTO notifications (user_id,title,message,type,dedupe_key)
        VALUES (?, ?, ?, 'booking', ?) ON DUPLICATE KEY UPDATE id=id
    ");
    foreach (findBookingsNeedingAttention($pdo) as $booking) {
        foreach ($reasons as $field => [$key, $title, $message]) {
            $count = (int)$booking[$field];
            if ($count === 0) continue;
            $counts[$field] += $count;
            $bookingId = (int)$booking['id'];
            foreach ($admins as $adminId) {
                $notify->execute([
                    (int)$adminId, $title, "Booking #$bookingId $message",
                    "watchdog:booking:$bookingId:$key:admin:$adminId",
                ]);
            }
        }
    }
    $counts['deleted_stale_worker_locations'] = cleanupExpiredWorkerLocations($pdo);
    return $counts;
}

function runLazyBookingMaintenance(PDO $pdo, ?callable $expiryRunner = null, ?callable $watchdogRunner = null): array {
    // Do not roll back/commit a caller's transaction or reenter on the same PDO.
    static $running = [];
    $connectionId = spl_object_id($pdo);
    if (isset($running[$connectionId])) return ['status'=>'locked'];
    if ($pdo->inTransaction()) throw new LogicException('Maintenance requires an independent transaction context.');
    $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lockStmt->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
    $lockResult = $lockStmt->fetchColumn();
    if ($lockResult === 0 || $lockResult === '0') {
        return ['status' => 'locked'];
    }
    if ($lockResult !== 1 && $lockResult !== '1') throw new RuntimeException('Maintenance lock is unavailable.');
    $running[$connectionId] = true;
    $operationFailure = null;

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

        $pdo->commit();

        // Keep the advisory lock across all tasks, but retain their existing
        // per-booking transactions and deduplicated notification behavior.
        if (!class_exists('BookingService', false)) require_once __DIR__ . '/classes/BookingService.php';
        $expiry = $expiryRunner !== null ? $expiryRunner($pdo)
            : (new BookingService($pdo, 0, 'system'))->expireStaleBookings();
        if (!is_array($expiry)) throw new UnexpectedValueException('Expiry task did not complete successfully.');
        $scheduleWarnings = (new BookingService($pdo, 0, 'system'))->warnUpcomingScheduleOverruns();
        $watchdog = $watchdogRunner !== null ? $watchdogRunner($pdo) : runBookingWatchdog($pdo);
        if (!is_array($watchdog)) throw new UnexpectedValueException('Watchdog task did not complete successfully.');
        // Completion means every required operation returned successfully.
        // Failure leaves the previous completion timestamp eligible for retry.
        $pdo->prepare('UPDATE system_jobs SET last_run_at=NOW(), lock_token=NULL, locked_until=NULL WHERE job_key=?')
            ->execute([BOOKING_MAINTENANCE_JOB_KEY]);
        return ['status' => 'ran', 'expiry' => $expiry, 'schedule_warnings' => $scheduleWarnings, 'watchdog' => $watchdog];
    } catch (Throwable $exception) {
        $operationFailure = $exception;
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    } finally {
        try {
            $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $releaseStmt->execute([BOOKING_MAINTENANCE_LOCK_NAME]);
            if ((int)$releaseStmt->fetchColumn() !== 1) throw new RuntimeException('Maintenance lock release failed.');
        } catch (Throwable $releaseFailure) {
            if ($operationFailure === null) throw $releaseFailure;
            // Keep the original task failure; record a second lock failure safely.
            logBookingMaintenanceFailure($releaseFailure, 'lock_release');
        } finally {
            unset($running[$connectionId]);
        }
    }
}

function logBookingMaintenanceFailure(Throwable $exception, string $phase): void {
    $phase = in_array($phase, ['lock_release','cron'], true) ? $phase : 'notification_poll';
    error_log('Booking maintenance failed; phase=' . $phase . '; category='
        . ($exception instanceof PDOException ? 'database' : 'internal') . '; line=' . $exception->getLine());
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
        // No SQL, message, trace, account identifiers or private request values.
        logBookingMaintenanceFailure($exception, 'notification_poll');
        return false;
    }
}
