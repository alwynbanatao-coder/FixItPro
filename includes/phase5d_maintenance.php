<?php
declare(strict_types=1);

require_once __DIR__ . '/classes/BookingCancellation.php';
require_once __DIR__ . '/classes/BookingPricing.php';
require_once __DIR__ . '/classes/SpecificQuoteReviewService.php';
require_once __DIR__ . '/classes/WorkerCredentialWatchdogService.php';

/** Authorized Phase 5D reminder & 7-day review-publication automation; fails closed outside approved targets. */
function phase5dEnabled(PDO $p): bool {
    if ($p->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307
        || !SpecificQuoteReviewService::schemaReady($p)) {
        return false;
    }
    $dbName = (string)$p->query('SELECT DATABASE()')->fetchColumn();
    if (getenv('FIXITPRO_PHASE3B_TEST') === '1' && $dbName === 'skilledworker_backupdb_test') {
        return true;
    }
    if (PHP_SAPI !== 'cli'
        || !defined('PHASE5D_AUTOMATION_ENABLED')
        || PHASE5D_AUTOMATION_ENABLED !== true
        || $dbName !== 'skilledworker_backupdb'
        || !BookingPricing::specificQuoteEnabled($p)) {
        return false;
    }
    return BookingPricing::isAuthorizedWorkspaceRoot(__DIR__ . '/..');
}

function phase5dNow(PDO $p): string {
    return (string)$p->query("SELECT DATE_FORMAT(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '+08:00'), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
}

/** One due slot per run: delayed execution never sends a backlog of old reminders. */
function phase5dSlot(string $eventAt, string $now, string $kind): ?string {
    $elapsed = strtotime($now . ' UTC') - strtotime($eventAt . ' UTC');
    if ($elapsed < 0) return null;
    if ($kind === 'review') {
        if ($elapsed >= 7 * 86400) return null;
        if ($elapsed < 86400) return 'h' . intdiv($elapsed, 3600);
        return 'd' . intdiv($elapsed, 86400);
    }
    return ($elapsed >= 3600 && $elapsed < 86400) ? 'h' . intdiv($elapsed, 3600) : null;
}

function phase5dReminderCandidates(PDO $p): array {
    $completion = $p->query("SELECT b.id FROM bookings b JOIN booking_travel_authorizations a ON a.booking_id=b.id
        WHERE b.booking_model='specific_quote' AND a.completion_status='submitted'
          AND a.worker_completion_submitted_at > DATE_SUB(NOW(), INTERVAL 1 DAY)
        ORDER BY a.worker_completion_submitted_at")->fetchAll(PDO::FETCH_COLUMN);
    $cash = $p->query("SELECT b.id FROM bookings b JOIN booking_payment_acknowledgments pa ON pa.booking_id=b.id
        WHERE pa.status='pending_customer' AND pa.reported_amount>0
          AND pa.worker_submitted_at > DATE_SUB(NOW(), INTERVAL 1 DAY)
        ORDER BY pa.worker_submitted_at")->fetchAll(PDO::FETCH_COLUMN);
    $reviews = $p->query("SELECT DISTINCT b.id FROM bookings b JOIN booking_travel_authorizations a ON a.booking_id=b.id
        WHERE b.booking_model='specific_quote' AND b.status IN ('completed','cancelled')
          AND a.work_started_at IS NOT NULL
          AND ((a.completion_status='confirmed' AND a.customer_completion_confirmed_at > DATE_SUB(NOW(), INTERVAL 7 DAY))
            OR EXISTS (SELECT 1 FROM booking_settlements s WHERE s.booking_id=b.id
              AND s.status='admin_resolved' AND s.admin_resolved_at > DATE_SUB(NOW(), INTERVAL 7 DAY)))
        ORDER BY b.id DESC")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_unique(array_map('intval', array_merge($completion, $cash, $reviews))));
}

function phase5dQueueBooking(PDO $p, int $bookingId, string $now): int {
    $p->beginTransaction();
    try {
        $bq = $p->prepare('SELECT id, customer_id, worker_id, booking_model FROM bookings WHERE id=? FOR UPDATE');
        $bq->execute([$bookingId]);
        $b = $bq->fetch(PDO::FETCH_ASSOC);
        if (!$b) { $p->commit(); return 0; }
        $specific = $b['booking_model'] === 'specific_quote';
        $queued = 0;
        $aq = $p->prepare('SELECT id, completion_status, worker_completion_submitted_at FROM booking_travel_authorizations WHERE booking_id=? ORDER BY id DESC LIMIT 1');
        $aq->execute([$bookingId]);
        $auth = $aq->fetch(PDO::FETCH_ASSOC);
        if ($specific && $auth && $auth['completion_status'] === 'submitted' && $auth['worker_completion_submitted_at']) {
            $slot = phase5dSlot($auth['worker_completion_submitted_at'], $now, 'ack');
            if ($slot !== null) {
                BookingCancellation::enqueue($p, (int)$b['customer_id'], 'Completion confirmation pending',
                    "Booking #{$bookingId}: Please confirm the completion report or dispute it if needed.", 'booking',
                    "booking:{$bookingId}:5d:completion:{$auth['id']}:{$auth['worker_completion_submitted_at']}:{$slot}:{$b['customer_id']}");
                ++$queued;
            }
        }
        $pq = $p->prepare('SELECT id, status, reported_amount, version, worker_submitted_at FROM booking_payment_acknowledgments WHERE booking_id=?');
        $pq->execute([$bookingId]);
        $payment = $pq->fetch(PDO::FETCH_ASSOC);
        if ($payment && $payment['status'] === 'pending_customer' && (float)$payment['reported_amount'] > 0 && $payment['worker_submitted_at']) {
            $payable = true;
            if ($specific) {
                $sq = $p->prepare('SELECT status,approved_settlement_amount FROM booking_settlements WHERE booking_id=? ORDER BY id DESC LIMIT 1');
                $sq->execute([$bookingId]);
                $settlement = $sq->fetch(PDO::FETCH_ASSOC);
                $payable = $settlement && in_array($settlement['status'], ['approved','admin_resolved'], true)
                    && (float)$settlement['approved_settlement_amount'] > 0;
            }
            $slot = phase5dSlot($payment['worker_submitted_at'], $now, 'ack');
            if ($payable && $slot !== null) {
                BookingCancellation::enqueue($p, (int)$b['customer_id'], 'Cash acknowledgment pending',
                    "Booking #{$bookingId}: Please confirm the worker's cash report or report a discrepancy.", 'booking',
                    "booking:{$bookingId}:5d:cash:{$payment['id']}:v{$payment['version']}:{$slot}:{$b['customer_id']}");
                ++$queued;
            }
        }
        $elig = $specific ? SpecificQuoteReviewService::eligibilityForBooking($p, $bookingId) : ['eligible'=>false];
        if ($elig['eligible'] && $elig['deadline_at']) {
            $base = date('Y-m-d H:i:s', strtotime($elig['deadline_at'] . ' -7 days'));
            $slot = phase5dSlot($base, $now, 'review');
            if ($slot !== null) {
                $rq = $p->prepare('SELECT reviewer_role,review_deadline_at FROM reviews WHERE booking_id=?');
                $rq->execute([$bookingId]);
                $submitted = [];
                $effectiveDeadline = $elig['deadline_at'];
                foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $review) {
                    $submitted[] = $review['reviewer_role'];
                    if ($review['review_deadline_at'] !== null && $review['review_deadline_at'] < $effectiveDeadline) {
                        $effectiveDeadline = $review['review_deadline_at'];
                    }
                }
                if ($now < $effectiveDeadline) {
                    foreach (['customer'=>(int)$b['customer_id'], 'worker'=>(int)$b['worker_id']] as $role=>$recipient) {
                        if (in_array($role, $submitted, true)) continue;
                        BookingCancellation::enqueue($p, $recipient, 'Your booking review is pending',
                            "Booking #{$bookingId}: You may submit your own review before the seven-day deadline.", 'review',
                            "booking:{$bookingId}:5d:review:{$role}:{$base}:{$slot}:{$recipient}");
                        ++$queued;
                    }
                }
            }
        }
        $p->commit();
        return $queued;
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
}

function runPhase5DAutomation(PDO $p, ?string $now = null): array {
    if (!phase5dEnabled($p)) return ['status'=>'disabled'];
    if ((int)$p->query("SELECT GET_LOCK('fixitpro_phase5d',0)")->fetchColumn() !== 1) return ['status'=>'overlap'];
    try {
        $now ??= phase5dNow($p);
        $result = ['status'=>'ok','queued'=>0,'published'=>0,'credential_expirations'=>null,'failures'=>0];
        try {
            $result['credential_expirations'] = (new WorkerCredentialWatchdogService($p))->executeAuditedSpecificServiceExpirations();
            if (($result['credential_expirations']['status'] ?? '') === 'overlap') {
                ++$result['failures'];
            }
        } catch (Throwable $e) {
            ++$result['failures'];
            error_log('Phase 5D specific-service credential expiration failed; retry on next run.');
        }
        foreach (phase5dReminderCandidates($p) as $bookingId) {
            try { $result['queued'] += phase5dQueueBooking($p, $bookingId, $now); }
            catch (Throwable $e) { ++$result['failures']; error_log('Phase 5D reminder booking failed; retry on next run.'); }
        }
        try { $result['published'] = SpecificQuoteReviewService::publishExpiredReviews($p); }
        catch (Throwable $e) { ++$result['failures']; error_log('Phase 5D review publication failed; retry on next run.'); }
        $delivery = phase5dDeliverOutbox($p, $now);
        $result['delivered'] = $delivery['delivered'];
        $result['failures'] += $delivery['failures'];
        if ($result['failures']) $result['status'] = 'retry_pending';
        return $result;
    } finally {
        $p->query("SELECT RELEASE_LOCK('fixitpro_phase5d')")->fetchColumn();
    }
}

/** Delivery rechecks pending state under the booking lock; stale queued slots are retired. */
function phase5dDeliverOutbox(PDO $p, ?string $now = null): array {
    $now ??= phase5dNow($p);
    $q = $p->query("SELECT id,dedupe_key FROM booking_notification_outbox WHERE delivered_at IS NULL
        AND next_attempt_at<=UTC_TIMESTAMP(3) AND dedupe_key LIKE 'booking:%:5d:%'
        ORDER BY id LIMIT 200");
    $result = ['delivered'=>0,'failures'=>0];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
        if (!preg_match('/^booking:([1-9][0-9]*):5d:(completion|cash|review):/', $candidate['dedupe_key'], $m)) continue;
        try {
            $p->beginTransaction();
            $bq = $p->prepare('SELECT id,customer_id,worker_id,booking_model FROM bookings WHERE id=? FOR UPDATE');
            $bq->execute([(int)$m[1]]);
            $booking = $bq->fetch(PDO::FETCH_ASSOC);
            $oq = $p->prepare('SELECT * FROM booking_notification_outbox WHERE id=? AND delivered_at IS NULL FOR UPDATE');
            $oq->execute([(int)$candidate['id']]);
            $row = $oq->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $valid = $booking && phase5dOutboxStillValid($p, $booking, $row, $now);
                if ($valid) {
                    // Update the existing unread reminder for the same event; read notices remain historical.
                    $exists = $p->prepare('SELECT id FROM notifications WHERE dedupe_key=?');
                    $exists->execute([$row['dedupe_key']]);
                    if (!$exists->fetchColumn()) {
                        $prefix = preg_replace('/:(?:h|d)[0-9]+:[0-9]+$/', ':%', (string)$row['dedupe_key']);
                        $old = $p->prepare("SELECT id FROM notifications WHERE user_id=? AND is_read=0 AND dedupe_key LIKE ? ORDER BY id DESC LIMIT 1 FOR UPDATE");
                        $old->execute([(int)$row['recipient_id'], $prefix]);
                        $oldId = $old->fetchColumn();
                        if ($oldId) {
                            $p->prepare('UPDATE notifications SET title=?,message=?,created_at=NOW(),dedupe_key=? WHERE id=?')
                                ->execute([$row['title'],$row['message'],$row['dedupe_key'],$oldId]);
                        } else {
                            $p->prepare('INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,?,?,?,?)')
                                ->execute([$row['recipient_id'],$row['title'],$row['message'],$row['type'],$row['dedupe_key']]);
                        }
                    }
                    ++$result['delivered'];
                }
                $p->prepare('UPDATE booking_notification_outbox SET delivered_at=UTC_TIMESTAMP(3),last_error=NULL WHERE id=?')->execute([$row['id']]);
            }
            $p->commit();
        } catch (Throwable $e) {
            if ($p->inTransaction()) $p->rollBack();
            ++$result['failures'];
            $p->prepare("UPDATE booking_notification_outbox SET attempts=attempts+1,
                next_attempt_at=DATE_ADD(UTC_TIMESTAMP(3), INTERVAL LEAST(3600,30*POW(2,LEAST(attempts,7))) SECOND),last_error='delivery_failed'
                WHERE id=? AND delivered_at IS NULL")->execute([(int)$candidate['id']]);
            error_log('Phase 5D reminder delivery failed; retry scheduled.');
        }
    }
    return $result;
}

function phase5dOutboxStillValid(PDO $p, array $b, array $row, string $now): bool {
    $key = (string)$row['dedupe_key'];
    $recipient = (int)$row['recipient_id'];
    if (str_contains($key, ':5d:completion:')) {
        $q = $p->prepare("SELECT id,worker_completion_submitted_at FROM booking_travel_authorizations WHERE booking_id=? AND completion_status='submitted' ORDER BY id DESC LIMIT 1");
        $q->execute([(int)$b['id']]);
        $a = $q->fetch(PDO::FETCH_ASSOC);
        return $a && phase5dSlot((string)$a['worker_completion_submitted_at'], $now, 'ack') !== null
            && $recipient === (int)$b['customer_id'] && str_contains($key, ":completion:{$a['id']}:{$a['worker_completion_submitted_at']}:");
    }
    if (str_contains($key, ':5d:cash:')) {
        $q = $p->prepare("SELECT pa.id,pa.version,pa.reported_amount,pa.worker_submitted_at,
                s.status AS settlement_status,s.approved_settlement_amount FROM booking_payment_acknowledgments pa
            LEFT JOIN booking_settlements s ON s.id=(SELECT MAX(s2.id) FROM booking_settlements s2 WHERE s2.booking_id=pa.booking_id)
            WHERE pa.booking_id=? AND pa.status='pending_customer' AND pa.reported_amount>0
            LIMIT 1");
        $q->execute([(int)$b['id']]);
        $a = $q->fetch(PDO::FETCH_ASSOC);
        return $a && ($b['booking_model'] !== 'specific_quote'
                || (in_array($a['settlement_status'], ['approved','admin_resolved'], true)
                    && (float)$a['approved_settlement_amount'] > 0))
            && phase5dSlot((string)$a['worker_submitted_at'], $now, 'ack') !== null
            && $recipient === (int)$b['customer_id'] && str_contains($key, ":cash:{$a['id']}:v{$a['version']}:");
    }
    if (preg_match('/^booking:[0-9]+:5d:review:(customer|worker):/', $key, $m)) {
        $role = $m[1];
        if ($recipient !== (int)$b[$role . '_id']) return false;
        $elig = SpecificQuoteReviewService::eligibilityForBooking($p, (int)$b['id']);
        if (!$elig['eligible'] || $elig['deadline_at'] <= $now) return false;
        $base = date('Y-m-d H:i:s', strtotime($elig['deadline_at'] . ' -7 days'));
        if (!str_contains($key, ":{$base}:")) return false;
        $q = $p->prepare('SELECT reviewer_role,review_deadline_at FROM reviews WHERE booking_id=?');
        $q->execute([(int)$b['id']]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $review) {
            if ($review['reviewer_role'] === $role || ($review['review_deadline_at'] !== null && $review['review_deadline_at'] <= $now)) return false;
        }
        return true;
    }
    return false;
}

/** A participant can request review after 24 hours; no lifecycle decision is made here. */
function phase5dEscalate(PDO $p, int $bookingId, int $actorId, string $role, string $kind, ?string $now = null): void {
    if (!phase5dEnabled($p) || !in_array($role, ['customer','worker'], true)
        || !in_array($kind, ['completion','cash'], true)) {
        throw new DomainException('Escalation is unavailable.', 403);
    }
    $p->beginTransaction();
    try {
        $bq = $p->prepare('SELECT id,customer_id,worker_id,booking_model FROM bookings WHERE id=? FOR UPDATE');
        $bq->execute([$bookingId]);
        $b = $bq->fetch(PDO::FETCH_ASSOC);
        if (!$b || (int)$b[$role . '_id'] !== $actorId
            || ($kind === 'completion' && $b['booking_model'] !== 'specific_quote')) {
            throw new DomainException('This booking is unavailable.', 403);
        }
        $event = null;
        if ($kind === 'completion') {
            $q = $p->prepare("SELECT id,worker_completion_submitted_at AS pending_at FROM booking_travel_authorizations
                WHERE booking_id=? AND completion_status='submitted' ORDER BY id DESC LIMIT 1");
            $q->execute([$bookingId]);
            $event = $q->fetch(PDO::FETCH_ASSOC);
        } else {
            $q = $p->prepare("SELECT pa.id,pa.worker_submitted_at AS pending_at,
                    s.status AS settlement_status,s.approved_settlement_amount FROM booking_payment_acknowledgments pa
                LEFT JOIN booking_settlements s ON s.id=(SELECT MAX(s2.id) FROM booking_settlements s2 WHERE s2.booking_id=pa.booking_id)
                WHERE pa.booking_id=? AND pa.status='pending_customer' AND pa.reported_amount>0
                LIMIT 1");
            $q->execute([$bookingId]);
            $event = $q->fetch(PDO::FETCH_ASSOC);
            if ($event && $b['booking_model'] === 'specific_quote'
                && (!in_array($event['settlement_status'], ['approved','admin_resolved'], true)
                    || (float)$event['approved_settlement_amount'] <= 0)) $event = null;
        }
        $now ??= phase5dNow($p);
        if (!$event || !$event['pending_at'] || strtotime($now . ' UTC') - strtotime($event['pending_at'] . ' UTC') < 86400) {
            throw new DomainException('This acknowledgment is not yet eligible for escalation.', 409);
        }
        $admins = $p->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($admins as $adminId) {
            BookingCancellation::enqueue($p, (int)$adminId, 'Unacknowledged booking action',
                "Booking #{$bookingId}: A participant requested administrator review of the pending {$kind} acknowledgment.",
                'booking', "booking:{$bookingId}:5d-escalation:{$kind}:{$event['id']}:{$event['pending_at']}:{$adminId}");
        }
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
}

/** Cross-booking pending indicators, including bookings outside paginated history. */
function phase5dPendingActions(PDO $p, int $userId, string $role): array {
    if (!phase5dEnabled($p) || !in_array($role, ['customer','worker'], true)) return [];
    $column = $role === 'customer' ? 'customer_id' : 'worker_id';
    $q = $p->prepare("SELECT b.id,b.booking_model, a.completion_status, a.worker_completion_submitted_at,
        pa.status AS payment_status, pa.worker_submitted_at AS payment_pending_at, pa.reported_amount
        FROM bookings b
        LEFT JOIN booking_travel_authorizations a ON a.booking_id=b.id AND a.id=(SELECT MAX(a2.id) FROM booking_travel_authorizations a2 WHERE a2.booking_id=b.id)
        LEFT JOIN booking_payment_acknowledgments pa ON pa.booking_id=b.id
        WHERE b.{$column}=?
          AND (a.completion_status='submitted' OR pa.status='pending_customer'
            OR (b.booking_model='specific_quote' AND b.status IN ('completed','cancelled'))) ORDER BY b.id DESC");
    $q->execute([$userId]);
    $now = phase5dNow($p);
    $actions = [];
    $ownReview = $p->prepare('SELECT COUNT(*) FROM reviews WHERE booking_id=? AND reviewer_role=?');
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $bid = (int)$b['id'];
        if ($b['completion_status'] === 'submitted' && $b['worker_completion_submitted_at']) {
            $late = strtotime($now . ' UTC') - strtotime($b['worker_completion_submitted_at'] . ' UTC') >= 86400;
            if ($role === 'customer' || $late) $actions[] = ['booking_id'=>$bid,'kind'=>'completion','late'=>$late];
        }
        if ($b['payment_status'] === 'pending_customer' && (float)$b['reported_amount'] > 0 && $b['payment_pending_at']) {
            $payable = true;
            if ($b['booking_model'] === 'specific_quote') {
                $sq = $p->prepare('SELECT status,approved_settlement_amount FROM booking_settlements WHERE booking_id=? ORDER BY id DESC LIMIT 1');
                $sq->execute([$bid]);
                $settlement = $sq->fetch(PDO::FETCH_ASSOC);
                $payable = $settlement && in_array($settlement['status'], ['approved','admin_resolved'], true)
                    && (float)$settlement['approved_settlement_amount'] > 0;
            }
            $late = strtotime($now . ' UTC') - strtotime($b['payment_pending_at'] . ' UTC') >= 86400;
            if ($payable && ($role === 'customer' || $late)) {
                $actions[] = ['booking_id'=>$bid,'kind'=>'cash','late'=>$late];
            }
        }
        $elig = $b['booking_model'] === 'specific_quote'
            ? SpecificQuoteReviewService::eligibilityForBooking($p, $bid) : ['eligible'=>false];
        if ($elig['eligible'] && $elig['deadline_at'] > $now) {
            $ownReview->execute([$bid,$role]);
            if ((int)$ownReview->fetchColumn() === 0) $actions[] = ['booking_id'=>$bid,'kind'=>'review','late'=>false];
        }
    }
    return $actions;
}
