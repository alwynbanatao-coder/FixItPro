<?php
declare(strict_types=1);
if (getenv('DB_NAME') !== 'skilledworker_backupdb_test' || getenv('DB_PORT') !== '3307'
    || getenv('FIXITPRO_PHASE3B_TEST') !== '1') throw new RuntimeException('Phase 5D requires isolated test rollout.');
$argv[1] = 'library';
require __DIR__ . '/test_specific_quote_travel_phase4a.php';
require_once __DIR__ . '/../includes/phase5d_maintenance.php';
require_once __DIR__ . '/../includes/classes/SpecificQuoteSettlementService.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';
require_once __DIR__ . '/../includes/notification_workflows.php';

$p = getDB();
if (!phase5dEnabled($p)) throw new RuntimeException('Connected test database guard failed.');
if (session_status() === PHP_SESSION_NONE) session_start();
$before = p4asnapshot($p); $triggers = p4atriggers($p);
$setup = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_setup'],
    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
fclose($pipes[0]); $fxJson = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR);
fclose($pipes[1]); fclose($pipes[2]);
if (proc_close($setup) !== 0) throw new RuntimeException('Fixture setup failed.');
$bid = (int)$fxJson['bid']; $fx = $fxJson['fx'];
p4acheck(str_contains(notificationDestination(['dedupe_key'=>"booking:{$bid}:5d:completion:x"], 'customer'),
        '/customer/tracking.php?id=' . $bid)
    && str_contains(notificationDestination(['dedupe_key'=>"booking:{$bid}:5d:review:x"], 'worker'),
        '/worker/dashboard.php?booking_id=' . $bid), 'Pending notices route directly to historical booking actions');
$future = static fn(string $at, int $sec): string => gmdate('Y-m-d H:i:s', strtotime($at . ' UTC') + $sec);
$noticeCount = static function (string $kind) use ($p, $bid): int {
    $q = $p->prepare('SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE ?');
    $q->execute(["booking:{$bid}:5d:{$kind}:%"]);
    return (int)$q->fetchColumn();
};
try {
    p4acheck(phase5dSlot('2026-11-01 00:00:00','2026-11-01 00:59:59','ack') === null
        && phase5dSlot('2026-11-01 00:00:00','2026-11-01 01:00:00','ack') === 'h1'
        && phase5dSlot('2026-11-01 00:00:00','2026-11-01 23:59:59','ack') === 'h23'
        && phase5dSlot('2026-11-01 00:00:00','2026-11-02 00:00:00','ack') === null,
        'Acknowledgment hourly boundaries and exact 24-hour cutoff');
    p4acheck(phase5dSlot('2026-11-01 00:00:00','2026-11-01 00:00:00','review') === 'h0'
        && phase5dSlot('2026-11-01 00:00:00','2026-11-02 00:00:00','review') === 'd1'
        && phase5dSlot('2026-11-01 00:00:00','2026-11-07 23:59:59','review') === 'd6'
        && phase5dSlot('2026-11-01 00:00:00','2026-11-08 00:00:00','review') === null,
        'Review hourly, daily and exact seven-day boundaries');

    $t = new SpecificQuoteTravelService($p);
    p4alogin($fx['worker'], 'worker');
    $auth = $t->requestReadiness($bid, 20, bin2hex(random_bytes(16)));
    p4alogin($fx['customer'], 'customer'); $t->confirmReadiness($bid, (int)$auth['id'], false);
    p4alogin($fx['worker'], 'worker'); $t->depart($bid);
    $t->confirmWorkerArrival($bid, 'manual', 'At the entrance.', 'GPS unavailable.');
    p4alogin($fx['customer'], 'customer'); $t->confirmCustomerArrival($bid, false); $t->acknowledgeCustomerSafety($bid, false);
    p4alogin($fx['worker'], 'worker'); $t->acknowledgeWorkerSafety($bid); $t->startWork($bid);
    $t->submitCompletionReport($bid, [$fx['services'][0]=>['status'=>'completed','reason'=>'Done']], 'Done.');
    $aq = $p->prepare('SELECT worker_completion_submitted_at FROM booking_travel_authorizations WHERE booking_id=?');
    $aq->execute([$bid]); $submitted = (string)$aq->fetchColumn();
    p4acheck(phase5dQueueBooking($p, $bid, $future($submitted, 3599)) === 0, 'No early completion reminder');
    $other = new PDO('mysql:host=' . DB_HOST . ';port=3307;dbname=skilledworker_backupdb_test;charset=utf8mb4',
        DB_USER, DB_PASS, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $p->query("SELECT GET_LOCK('fixitpro_phase5d',0)")->fetchColumn();
    p4acheck(runPhase5DAutomation($other, $future($submitted,3600))['status'] === 'overlap',
        'Overlapping CLI run exits without duplicate side effects');
    $p->query("SELECT RELEASE_LOCK('fixitpro_phase5d')")->fetchColumn();
    $other->beginTransaction();
    $other->prepare('SELECT id FROM bookings WHERE id=? FOR UPDATE')->execute([$bid]);
    $p->exec('SET innodb_lock_wait_timeout=1');
    $blocked = runPhase5DAutomation($p, $future($submitted,3600));
    p4acheck($blocked['status'] === 'retry_pending' && $noticeCount('completion') === 0,
        'Lock timeout leaves reminder eligible for retry without side effects');
    $other->rollBack();
    $p->exec('SET innodb_lock_wait_timeout=50');
    $run = runPhase5DAutomation($p, $future($submitted, 3600));
    p4acheck($run['status'] === 'ok' && $noticeCount('completion') === 1, 'CLI automation delivers first completion reminder without page visit');
    runPhase5DAutomation($p, $future($submitted, 3600));
    p4acheck($noticeCount('completion') === 1, 'Repeated run deduplicates completion reminder');
    runPhase5DAutomation($p, $future($submitted, 7200));
    p4acheck($noticeCount('completion') === 1, 'Next hour updates existing unread reminder');
    p4areject(fn()=>phase5dEscalate($p,$bid,$fx['worker'],'worker','completion',$future($submitted,86399)),
        'Escalation denied before 24 hours', 'not yet eligible');
    p4areject(fn()=>phase5dEscalate($p,$bid,$fx['otherCustomer'],'customer','completion',$future($submitted,86400)),
        'Foreign participant cannot escalate booking', 'unavailable');
    phase5dEscalate($p,$bid,$fx['worker'],'worker','completion',$future($submitted,86400));
    phase5dEscalate($p,$bid,$fx['customer'],'customer','completion',$future($submitted,86400));
    $e = $p->prepare("SELECT COUNT(*) FROM booking_notification_outbox WHERE dedupe_key LIKE ?");
    $e->execute(["booking:{$bid}:5d-escalation:completion:%"]);
    $adminCount = (int)$p->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
    p4acheck((int)$e->fetchColumn() === $adminCount, 'Both parties may request one idempotent escalation per admin after 24 hours');
    runPhase5DAutomation($p, $future($submitted,86400));
    p4acheck($noticeCount('completion') === 1, 'No completion reminders after 24 hours');
    phase5dQueueBooking($p, $bid, $future($submitted, 10800));
    $staleQ = $p->prepare('SELECT * FROM booking_notification_outbox WHERE dedupe_key LIKE ? ORDER BY id DESC LIMIT 1');
    $staleQ->execute(["booking:{$bid}:5d:completion:%:h3:%"]);
    $queuedCompletion = $staleQ->fetch(PDO::FETCH_ASSOC);
    $p->beginTransaction();
    $p->prepare("UPDATE booking_travel_authorizations SET completion_status='disputed',
        customer_completion_disputed_at=NOW(),customer_completion_dispute_reason='Synthetic defect dispute.' WHERE booking_id=?")
        ->execute([$bid]);
    p4acheck(!phase5dOutboxStillValid($p, ['id'=>$bid,'customer_id'=>$fx['customer'],'worker_id'=>$fx['worker']],
        $queuedCompletion, $future($submitted,10800)), 'Disputed completion suppresses queued reminder');
    $p->rollBack();
    p4alogin($fx['customer'], 'customer'); $t->confirmCompletion($bid, false);
    $beforeStale = $noticeCount('completion');
    phase5dDeliverOutbox($p, $future($submitted, 10800));
    p4acheck($noticeCount('completion') === $beforeStale, 'Queued completion reminder is retired after late confirmation');
    runPhase5DAutomation($p, $future($submitted, 90000));
    p4acheck($noticeCount('completion') === 1, 'Late customer completion confirmation preserved and stops reminders');

    $s = new SpecificQuoteSettlementService($p);
    p4acheck((int)$p->query("SELECT COUNT(*) FROM booking_settlements WHERE booking_id={$bid}")->fetchColumn() === 1,
        'Conditional policy established one settlement for unchanged full completion');
    $settlement = SpecificQuoteSettlementService::latestForBooking($p, $bid);
    p4acheck($settlement && $settlement['status'] === 'approved'
        && $settlement['settlement_type'] === 'full'
        && (string)$settlement['approved_settlement_amount'] === '500.00',
        'Unchanged full completion uses the latest approved quotation without manual proposal');
    $pay = new PaymentAcknowledgmentService($p);
    p4alogin($fx['worker'], 'worker'); $payment = $pay->recordCash($bid,$fx['worker'],'500.00','Cash received.');
    $pq = $p->prepare('SELECT worker_submitted_at FROM booking_payment_acknowledgments WHERE booking_id=?');
    $pq->execute([$bid]); $paidAt = (string)$pq->fetchColumn();
    $r = runPhase5DAutomation($p, $future($paidAt,3600));
    p4acheck($r['status'] === 'ok' && $noticeCount('cash') === 1, 'Cash acknowledgment reminder delivered from worker submission timestamp');
    $p->prepare("INSERT INTO booking_settlements
        (booking_id,accepted_quotation_id,agreed_quote_total,proposed_settlement_amount,
         approved_settlement_amount,settlement_type,status,proposed_by_id,proposed_by_role,
         adjustment_notes,itemized_breakdown_json)
        SELECT booking_id,accepted_quotation_id,agreed_quote_total,proposed_settlement_amount,
               NULL,settlement_type,'proposed',proposed_by_id,proposed_by_role,
               'Synthetic pending replacement.',itemized_breakdown_json
        FROM booking_settlements WHERE id=?")->execute([(int)$settlement['id']]);
    $newerSettlementId = (int)$p->lastInsertId();
    phase5dQueueBooking($p, $bid, $future($paidAt,7200));
    $q = $p->prepare('SELECT COUNT(*) FROM booking_notification_outbox WHERE dedupe_key LIKE ?');
    $q->execute(["booking:{$bid}:5d:cash:%:h2:%"]);
    $customerActions = phase5dPendingActions($p, (int)$fx['customer'], 'customer');
    p4acheck((int)$q->fetchColumn() === 0
        && !array_filter($customerActions, fn($a) => $a['booking_id']===$bid && $a['kind']==='cash'),
        'Newer pending settlement suppresses old approved cash reminders and action indicator');
    $p->prepare('DELETE FROM booking_settlements WHERE id=?')->execute([$newerSettlementId]);
    phase5dQueueBooking($p, $bid, $future($paidAt,7200));
    $staleQ->execute(["booking:{$bid}:5d:cash:%:h2:%"]);
    $queuedCash = $staleQ->fetch(PDO::FETCH_ASSOC);
    $p->beginTransaction();
    $p->prepare("UPDATE booking_payment_acknowledgments SET status='disputed' WHERE booking_id=?")->execute([$bid]);
    p4acheck(!phase5dOutboxStillValid($p, ['id'=>$bid,'customer_id'=>$fx['customer'],'worker_id'=>$fx['worker']],
        $queuedCash, $future($paidAt,7200)), 'Disputed cash report suppresses queued reminder');
    $p->rollBack();
    p4alogin($fx['customer'], 'customer'); $pay->confirmPayment($bid,$fx['customer'],$payment['version'],$payment['reported_amount']);
    $beforeStaleCash = $noticeCount('cash');
    phase5dDeliverOutbox($p, $future($paidAt,7200));
    p4acheck($noticeCount('cash') === $beforeStaleCash, 'Queued cash reminder is retired after confirmation');
    runPhase5DAutomation($p, $future($paidAt,7200));
    p4acheck($noticeCount('cash') === 1, 'Cash confirmation stops reminders');

    $baseQ = $p->prepare('SELECT customer_completion_confirmed_at FROM booking_travel_authorizations WHERE booking_id=?');
    $baseQ->execute([$bid]); $reviewAt = (string)$baseQ->fetchColumn();
    $p->prepare('DELETE FROM booking_notification_outbox WHERE dedupe_key LIKE ?')->execute(["booking:{$bid}:5d:review:%"]);
    $p->prepare('DELETE FROM notifications WHERE dedupe_key LIKE ?')->execute(["booking:{$bid}:5d:review:%"]);
    runPhase5DAutomation($p, $future($reviewAt, 86400));
    $q = $p->prepare("SELECT COUNT(DISTINCT recipient_id) FROM booking_notification_outbox WHERE dedupe_key LIKE ?");
    $q->execute(["booking:{$bid}:5d:review:%"]);
    p4acheck((int)$q->fetchColumn() === 2, 'Independent review reminders for both eligible participants');
    $reviewService = new SpecificQuoteReviewService($p);
    p4alogin($fx['customer'], 'customer'); $reviewService->submitOrEditReview($bid,4,'Private customer review.');
    runPhase5DAutomation($p, $future($reviewAt, 2*86400));
    $q = $p->prepare("SELECT COUNT(*) FROM booking_notification_outbox WHERE dedupe_key LIKE ? AND recipient_id=?");
    $q->execute(["booking:{$bid}:5d:review:%",$fx['customer']]);
    p4acheck((int)$q->fetchColumn() === 1, 'Submitted customer stops receiving review reminders');
    $q = $p->prepare('SELECT COUNT(*) FROM reviews WHERE booking_id=? AND is_published=1');
    $q->execute([$bid]); p4acheck((int)$q->fetchColumn() === 0, 'Review reminders preserve dual-blind unpublished state');
    $p->prepare('UPDATE reviews SET review_deadline_at=DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE booking_id=?')->execute([$bid]);
    p4acheck(runPhase5DAutomation($p)['published'] === 1
        && runPhase5DAutomation($p)['published'] === 0,
        'CLI deadline stage publishes existing review once without generating a rating or requiring a page visit');
    $avg = $p->prepare('SELECT avg_rating FROM worker_profiles WHERE user_id=?');
    $avg->execute([$fx['worker']]);
    p4acheck((float)$avg->fetchColumn() === 4.0, 'Scheduled customer-review publication recalculates worker DSS rating');
} finally {
    $p->prepare('DELETE FROM booking_notification_outbox WHERE dedupe_key LIKE ? OR dedupe_key LIKE ?')
        ->execute(["booking:{$bid}:5d:%", "booking:{$bid}:5d-escalation:%"]);
    $cleanup = proc_open([PHP_BINARY, __DIR__ . '/test_specific_quote_travel_phase4a.php', 'browser_cleanup'],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $out);
    fwrite($out[0], json_encode($fxJson, JSON_THROW_ON_ERROR)); fclose($out[0]);
    $cleanResult = stream_get_contents($out[1]) . stream_get_contents($out[2]); fclose($out[1]); fclose($out[2]);
    if (proc_close($cleanup) !== 0) throw new RuntimeException('Fixture cleanup failed: ' . $cleanResult);
}
p4acheck($before === p4asnapshot($p) && $triggers === p4atriggers($p),
    'Phase 5D restores exact test rows and trigger fingerprints');
echo "ALL PHASE 5D AUTOMATION CHECKS PASSED\n";
