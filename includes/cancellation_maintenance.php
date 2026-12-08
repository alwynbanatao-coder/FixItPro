<?php
require_once __DIR__ . '/classes/BookingService.php';

function escalateBookingCancellationCases(PDO $pdo): array
{
    $result = ['status'=>'ok','escalated'=>0,'alerts'=>0,'failures'=>0,'retry_record_failures'=>0];
    $service = new BookingService($pdo, 0, 'system');
    $due = $pdo->query("SELECT id,booking_id FROM booking_cancellation_cases
        WHERE state='pending_counterparty' AND reply_due_at<=UTC_TIMESTAMP(3)
          AND (escalation_retry_at IS NULL OR escalation_retry_at<=UTC_TIMESTAMP(3))
        ORDER BY COALESCE(escalation_retry_at,reply_due_at),id LIMIT 100")->fetchAll();
    $retry = $pdo->prepare("UPDATE booking_cancellation_cases
        SET escalation_retry_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL LEAST(3600,300*POW(2,LEAST(escalation_attempts,4))) SECOND),
            escalation_attempts=LEAST(escalation_attempts+1,1000000)
        WHERE id=? AND state='pending_counterparty' AND reply_due_at<=UTC_TIMESTAMP(3)
          AND (escalation_retry_at IS NULL OR escalation_retry_at<=UTC_TIMESTAMP(3))");
    foreach ($due as $case) {
        try {
            $service->changeCancellation((int)$case['booking_id'],'escalate_cancellation',[
                'case_id'=>(string)$case['id'],
                'case_request_key'=>substr(hash('sha256','escalate:' . $case['id']),0,32),
            ]);
            ++$result['escalated'];
        } catch (Throwable $exception) {
            if ($exception instanceof DomainException && $exception->getMessage() === BookingCancellation::CONFLICT) continue;
            ++$result['failures'];
            try {
                $retry->execute([$case['id']]);
            } catch (Throwable $retryFailure) {
                ++$result['retry_record_failures'];
                error_log('Cancellation escalation backoff could not be saved.');
            }
            error_log('Cancellation escalation failed and remains eligible for retry.');
        }
    }

    // Oldest unsent review milestones first. The case lock linearizes the alert with a decision.
    $alerts = $pdo->query("SELECT c.id,c.booking_id,u.id AS recipient,ages.days
        FROM booking_cancellation_cases c
        CROSS JOIN (SELECT 5 AS days UNION ALL SELECT 6 UNION ALL SELECT 7) ages
        JOIN users u ON u.role='admin' AND u.is_active=1
        LEFT JOIN booking_notification_outbox o ON o.dedupe_key=CONCAT('booking:',c.booking_id,':cancellation:',c.id,':age:',ages.days,':',u.id)
        WHERE c.state='pending_admin' AND c.opened_at<=DATE_SUB(UTC_TIMESTAMP(3),INTERVAL ages.days DAY)
          AND o.id IS NULL ORDER BY c.opened_at,c.id,ages.days,u.id LIMIT 100")->fetchAll();
    $check = $pdo->prepare("SELECT id FROM booking_cancellation_cases WHERE id=? AND state='pending_admin' FOR UPDATE");
    foreach ($alerts as $alert) {
        try {
            $pdo->beginTransaction();
            $check->execute([$alert['id']]);
            if ($check->fetchColumn()) {
                BookingCancellation::enqueue($pdo,(int)$alert['recipient'],'Cancellation Review Due',
                    'A cancellation case has been open for at least ' . (int)$alert['days'] . ' days.',
                    'booking','booking:' . $alert['booking_id'] . ':cancellation:' . $alert['id'] . ':age:' . $alert['days'] . ':' . $alert['recipient']);
                ++$result['alerts'];
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ++$result['failures'];
            error_log('Cancellation milestone alert failed and remains eligible for retry.');
        }
    }
    $result['backlog'] = $pdo->query("SELECT COUNT(*) AS due,
        COALESCE(MAX(TIMESTAMPDIFF(SECOND,reply_due_at,UTC_TIMESTAMP(3))),0) AS oldest_seconds,
        COUNT(escalation_retry_at) AS retrying FROM booking_cancellation_cases
        WHERE state='pending_counterparty' AND reply_due_at<=UTC_TIMESTAMP(3)")->fetch();
    if ($result['failures'] > 0) $result['status'] = 'retry_pending';
    return $result;
}

function deliverBookingNotificationOutbox(PDO $pdo): array
{
    $ids = $pdo->query("SELECT id FROM booking_notification_outbox WHERE delivered_at IS NULL
        AND next_attempt_at<=UTC_TIMESTAMP(3) AND dedupe_key NOT LIKE 'booking:%:5d:%'
        ORDER BY next_attempt_at,id LIMIT 100")->fetchAll(PDO::FETCH_COLUMN);
    $read = $pdo->prepare('SELECT * FROM booking_notification_outbox WHERE id=? AND delivered_at IS NULL
        AND next_attempt_at<=UTC_TIMESTAMP(3) FOR UPDATE');
    $write = $pdo->prepare('INSERT INTO notifications (user_id,title,message,type,dedupe_key)
        VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
    $mark = $pdo->prepare('UPDATE booking_notification_outbox SET delivered_at=UTC_TIMESTAMP(3),last_error=NULL WHERE id=?');
    $retry = $pdo->prepare("UPDATE booking_notification_outbox
        SET next_attempt_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL LEAST(3600,30*POW(2,LEAST(attempts,7))) SECOND),
            attempts=LEAST(attempts+1,1000000),last_error='delivery_failed'
        WHERE id=? AND delivered_at IS NULL AND next_attempt_at<=UTC_TIMESTAMP(3)");
    $result = ['status'=>'ok','delivered'=>0,'failures'=>0,'retry_record_failures'=>0];
    foreach ($ids as $id) {
        try {
            $pdo->beginTransaction();
            $read->execute([$id]);
            $row = $read->fetch();
            if ($row) {
                $write->execute([$row['recipient_id'],$row['title'],$row['message'],$row['type'],$row['dedupe_key']]);
                $mark->execute([$id]);
            }
            $pdo->commit();
            if ($row) ++$result['delivered'];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ++$result['failures'];
            try {
                $retry->execute([$id]);
            } catch (Throwable $retryFailure) {
                ++$result['retry_record_failures'];
                error_log('Booking outbox backoff could not be saved.');
            }
            error_log('Booking outbox delivery failed and remains pending for retry.');
        }
    }
    $result['backlog'] = $pdo->query("SELECT COUNT(*) AS pending,
        COALESCE(MAX(TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP(3))),0) AS oldest_seconds,
        COUNT(last_error) AS retrying FROM booking_notification_outbox WHERE delivered_at IS NULL")->fetch();
    if ($result['failures'] > 0) $result['status'] = 'retry_pending';
    return $result;
}

/** Run each stage even when an earlier stage fails, returning only safe diagnostics. */
function runBookingCliStages(PDO $pdo, array $stages): array
{
    $result = ['status'=>'ok','stages'=>[]];
    foreach ($stages as $name=>$run) {
        try {
            $result['stages'][$name] = $run($pdo);
        } catch (Throwable $exception) {
            error_log('Booking maintenance stage failed: ' . $name . '.');
            $result['stages'][$name] = ['status'=>'failed','failures'=>1];
        }
        if (($result['stages'][$name]['failures'] ?? 0) > 0) $result['status'] = 'failed';
    }
    return $result;
}
