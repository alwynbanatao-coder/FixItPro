<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();

$statusFilter = $_GET['status'] ?? '';
$search = trim($_GET['q'] ?? '');
$page = max(1,(int)($_GET['page']??1));
$limit = ITEMS_PER_PAGE; $offset = ($page-1)*$limit;

// ── Handle Overtime Confirmation POST ────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_overtime_price') {
    verifyCsrf();
    require_once __DIR__ . '/../includes/overtime_approval.php';
    try {
        $approval = approveOvertimeBilling($pdo, (int)$_SESSION['user_id'], $_POST);
        flash('success', 'Overtime billing confirmed for Booking #' . $approval['booking_id'] . ' at ₱' . number_format($approval['price'], 2));
    } catch (Throwable $exception) {
        if ($exception instanceof InvalidArgumentException || ($exception instanceof RuntimeException && !$exception instanceof PDOException)) {
            flash('error', $exception->getMessage());
        } else {
            error_log('Overtime billing approval failed: ' . $exception->getMessage());
            flash('error', 'Could not confirm billing. Please refresh and try again.');
        }
    }
    redirect('/admin/bookings.php' . ($statusFilter ? '?status=' . urlencode($statusFilter) : ''));
}

// ── Overtime count ───────────────────────────────────────────
$overtimeCount = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE requires_admin_review = 1")->fetchColumn();

$where = '1'; $params = [];
if ($statusFilter === 'overtime_review') {
    $where .= ' AND b.requires_admin_review = 1';
} elseif ($statusFilter) {
    $where .= ' AND b.status=?';
    $params[] = $statusFilter;
}
if ($search) {
    $where .= ' AND (cu.name LIKE ? OR wu.name LIKE ?)';
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings b JOIN users cu ON b.customer_id=cu.id JOIN users wu ON b.worker_id=wu.id WHERE $where");
$countStmt->execute($params);
$totalCount = (int)$countStmt->fetchColumn();
$totalPages = ceil($totalCount/$limit);

$stmt = $pdo->prepare("
    SELECT b.*, c.name AS service, c.icon, cu.name AS customer, wu.name AS worker, b.hourly_rate_snapshot AS hourly_rate
    FROM bookings b
    JOIN categories c ON b.category_id=c.id
    JOIN users cu ON b.customer_id=cu.id
    JOIN users wu ON b.worker_id=wu.id
    LEFT JOIN worker_profiles wp ON wp.user_id=b.worker_id
    WHERE $where ORDER BY b.created_at DESC LIMIT $limit OFFSET $offset
");
$stmt->execute($params);
$bookings = $stmt->fetchAll();

$arrivalRequestsStmt = $pdo->prepare("
    SELECT ar.id AS request_id, ar.booking_id, ar.reason, ar.gps_failure_details, ar.requested_at,
           b.status, b.scheduled_at, b.address, b.destination_confirmed, b.travel_started_at, b.travel_started_at_ms, b.proposed_time, cu.name AS customer, wu.name AS worker
    FROM booking_arrival_requests ar
    JOIN bookings b ON b.id=ar.booking_id
    JOIN users cu ON cu.id=b.customer_id
    JOIN users wu ON wu.id=b.worker_id
    WHERE ar.status='pending'
    ORDER BY ar.requested_at ASC
");
$arrivalRequestsStmt->execute();
$arrivalRequests = $arrivalRequestsStmt->fetchAll();

$pageTitle = 'Bookings';
include __DIR__ . '/../includes/header.php';
?>

<script>
window.currentRate = 0;
window.openOvertimeModal = function(booking) {
    document.getElementById('modalBookingId').value = booking.id;
    document.getElementById('modalBookingNum').innerText = booking.id;
    document.getElementById('modalCustomer').innerText = booking.customer;
    document.getElementById('modalWorker').innerText = booking.worker;
    document.getElementById('modalStartedAt').innerText = booking.started_at || 'N/A';
    document.getElementById('modalCompletedAt').innerText = booking.completed_at || 'N/A';
    
    window.currentRate = booking.hourly_rate_snapshot === null ? null : Number(booking.hourly_rate_snapshot);
    document.getElementById('modalHourlyRate').innerText = booking.hourly_rate_snapshot === null ? 'Unknown — manual evidence required' : window.currentRate.toFixed(2);

    let actualHours = 0;
    if (booking.started_at && booking.completed_at) {
        let diff = (new Date(booking.completed_at) - new Date(booking.started_at)) / 3600000;
        actualHours = Math.max(0.1, diff);
    }
    document.getElementById('modalActualHours').innerText = actualHours.toFixed(1);

    // Default to capped 8.0 hours
    let defaultHours = 8.0;
    document.getElementById('modalHoursInput').value = defaultHours;
    document.getElementById('modalPriceInput').value = booking.hourly_rate_snapshot === null ? '' : (defaultHours * window.currentRate).toFixed(2);
    document.getElementById('modalNotes').value = window.currentRate === null ? '' : `Billing review: actual duration was ${actualHours.toFixed(1)} hrs. Confirmed ${defaultHours} billable hours at ₱${window.currentRate.toFixed(2)}/hr.`;

    document.getElementById('overtimeModal').style.display = 'flex';
};

window.recalcPrice = function() {
    if (window.currentRate === null) return;
    let hrs = parseFloat(document.getElementById('modalHoursInput').value) || 0;
    document.getElementById('modalPriceInput').value = (hrs * window.currentRate).toFixed(2);
};

window.closeOvertimeModal = function() {
    document.getElementById('overtimeModal').style.display = 'none';
};
</script>

<div class="page-header">
  <div><h1>Booking Monitor</h1><p>Track all platform bookings in real-time and review overtime billing.</p></div>
</div>

<?php if ($arrivalRequests): ?>
<section class="card" style="margin-bottom:1.5rem">
  <h2>Manual Arrival Requests</h2>
  <p>Approve only when customer confirmation is unavailable and independent supporting evidence is recorded. Approval is never labelled GPS-verified.</p>
  <?php foreach ($arrivalRequests as $request): ?>
  <div style="border-top:1px solid var(--border);padding:1rem 0">
    <strong>Booking #<?= (int)$request['booking_id'] ?> · <?= e($request['worker']) ?> → <?= e($request['customer']) ?></strong>
    <div style="font-size:.85rem;color:var(--text-secondary);margin:.4rem 0">
      <div>State: <?= e($request['status']) ?> · Scheduled: <?= e($request['scheduled_at']) ?></div>
      <div>Reason: <?= e($request['reason']) ?></div>
      <div>GPS failure: <?= e($request['gps_failure_details']) ?></div>
      <div>Exact destination: <?= $request['destination_confirmed'] ? 'Customer-confirmed pin' : 'Unconfirmed — GPS arrival unavailable' ?></div>
      <div>Travel started: <?= e($request['travel_started_at'] ?? 'Not authorized') ?> · Request: <?= e($request['requested_at']) ?></div>
    </div>
    <?php if ($request['status'] === 'accepted' && !empty($request['travel_started_at_ms']) && empty($request['proposed_time'])): ?>
    <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;max-width:720px">
      <input type="hidden" name="action" value="approve_manual_arrival">
      <input type="hidden" name="id" value="<?= (int)$request['booking_id'] ?>">
      <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <label>Why customer confirmation could not be obtained
        <textarea name="resolution_reason" class="form-control" rows="2" required minlength="10"></textarea>
      </label>
      <label>Independent evidence supporting arrival
        <textarea name="independent_evidence" class="form-control" rows="2" required minlength="10"></textarea>
      </label>
      <button type="submit" class="btn btn-primary" data-confirm="Approve manual arrival? This will end precise live tracking and will not mark GPS verification.">Approve manual arrival</button>
    </form>
    <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="margin-top:.5rem">
      <input type="hidden" name="action" value="reject_manual_arrival">
      <input type="hidden" name="id" value="<?= (int)$request['booking_id'] ?>">
      <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <label>Reason for rejection<textarea class="form-control" name="resolution_reason" maxlength="2000" rows="2" required></textarea></label>
      <button type="submit" class="btn btn-secondary" data-confirm="Reject this manual arrival request? The booking will remain accepted.">Reject arrival request</button>
    </form>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- Status Pills -->
<div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.5rem;align-items:center;">
  <?php foreach (['','pending','accepted','arrived','overdue','completed','cancelled'] as $s): ?>
  <a href="?status=<?= $s ?>" class="btn btn-sm <?= $statusFilter===$s?'btn-primary':'btn-ghost' ?>">
    <?= $s ? ucwords(str_replace('_', ' ', $s)) : 'All' ?>
  </a>
  <?php endforeach; ?>
  <a href="?status=overtime_review" class="btn btn-sm <?= $statusFilter==='overtime_review'?'btn-primary':'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:6px;">
    Overtime Review
    <?php if ($overtimeCount > 0): ?>
      <span class="badge" style="background:#EF4444;color:#fff;font-size:0.65rem;padding:2px 6px;"><?= $overtimeCount ?></span>
    <?php endif; ?>
  </a>
  <form method="GET" style="margin-left:auto;display:flex;gap:.5rem">
    <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
    <input type="text" name="q" class="form-control" style="max-width:220px" placeholder="Search customer/worker…" value="<?= e($search) ?>">
    <button type="submit" class="btn btn-primary btn-sm">Go</button>
  </form>
</div>

<div class="table-wrapper">
  <div class="table-header">
    <h3>Bookings <span class="badge badge-neutral"><?= $totalCount ?></span></h3>
  </div>
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Customer</th>
        <th>Worker</th>
        <th>Scheduled</th>
        <th>Status</th>
        <th>Duration</th>
        <th>Price</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($bookings)): ?>
      <tr>
        <td colspan="9" style="text-align:center;padding:2rem;color:var(--text-muted)">No bookings found matching criteria.</td>
      </tr>
      <?php endif; ?>
      <?php foreach ($bookings as $b): 
        $rawDuration = null;
        if ($b['started_at'] && $b['completed_at']) {
            $rawDuration = round((strtotime($b['completed_at']) - strtotime($b['started_at'])) / 3600, 2);
        }
      ?>
      <tr>
        <td style="color:var(--text-muted);font-size:.8rem">#<?= $b['id'] ?></td>
        <td><span style="display:inline-flex;align-items:center;gap:6px;"><?= getCategoryIconSvg($b['icon'] ?? $b['service'], 16) ?> <?= e($b['service']) ?></span></td>
        <td style="font-size:.875rem"><?= e($b['customer']) ?></td>
        <td style="font-size:.875rem"><?= e($b['worker']) ?></td>
        <td style="font-size:.8rem"><?= date('M d, Y g:i A', strtotime($b['scheduled_at'])) ?></td>
        <td>
          <span data-status="<?= $b['status'] ?>"><?= ucwords(str_replace('_', ' ', $b['status'])) ?></span>
          <?php if (!empty($b['requires_admin_review'])): ?>
            <span class="badge" style="background:rgba(245,158,11,0.2);color:#D97706;border:1px solid #F59E0B;font-size:0.68rem;display:inline-block;margin-top:3px;">Billing Review Required</span>
          <?php endif; ?>
        </td>
        <td style="font-size:.8rem">
          <?php if ($b['estimated_duration_hours'] !== null): ?><small>Estimated: <?= (int)$b['estimated_duration_hours'] ?> hrs</small><br><?php endif; ?>
          <?php if ($b['actual_duration_hours'] !== null): ?><small>Actual: <?= number_format((float)$b['actual_duration_hours'], 2) ?> hrs</small><br><?php endif; ?>
          <?php if ($b['duration_hours']): ?>
            Billable: <?= number_format($b['duration_hours'], 1) ?> hrs
          <?php elseif ($rawDuration !== null): ?>
            <span style="color:#D97706;font-weight:600;"><?= $rawDuration ?> hrs</span>
          <?php else: ?>
            —
          <?php endif; ?>
        </td>
        <td style="font-size:.875rem">
          <?php if (!empty($b['requires_admin_review'])): ?>
            <span style="color:#D97706;font-weight:700;font-size:0.8rem;">Pending Review</span>
          <?php elseif ($b['total_price'] !== null): ?>
            ₱<?= number_format($b['total_price'],2) ?>
          <?php elseif ($b['estimated_labor_cost'] !== null): ?>
            Est. ₱<?= number_format($b['estimated_labor_cost'],2) ?>
          <?php else: ?>
            —
          <?php endif; ?>
        </td>
        <td>
          <?php if (!empty($b['requires_admin_review'])): ?>
            <button type="button" class="btn btn-sm btn-primary" onclick='openOvertimeModal(<?= json_encode($b, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>)'>
              Review Price
            </button>
          <?php elseif ($b['status'] === 'overdue'): ?>
            <form method="POST" action="<?= BASE_URL ?>/api/booking.php">
              <input type="hidden" name="action" value="cancel">
              <input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <button type="submit" class="btn btn-sm btn-danger" data-confirm-danger="Close this overdue booking after reviewing its history?">Close booking</button>
            </form>
          <?php else: ?>
            <span style="color:var(--text-muted);font-size:.8rem">—</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-top:1.5rem">
  <?php for ($i=1;$i<=$totalPages;$i++): ?>
  <a href="?page=<?= $i ?>&status=<?= $statusFilter ?>&q=<?= urlencode($search) ?>"
     class="btn btn-sm <?= $i===$page?'btn-primary':'btn-ghost' ?>"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<!-- ── Overtime Review Modal ─────────────────────────────────── -->
<div id="overtimeModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.65);z-index:9999;align-items:center;justify-content:center;padding:1rem;">
  <div style="background:var(--bg-primary);border:1px solid var(--border);border-radius:12px;max-width:520px;width:100%;box-shadow:0 20px 25px -5px rgba(0,0,0,0.5);overflow:hidden;">
    <div style="padding:1.25rem;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;">
      <h3 style="margin:0;font-size:1.1rem;display:flex;align-items:center;gap:8px;">
        <span style="color:#F59E0B;"><?= svgIcon('alert', 20) ?></span> Confirm Overtime Billing
      </h3>
      <button type="button" onclick="closeOvertimeModal()" style="background:none;border:none;color:var(--text-muted);font-size:1.5rem;cursor:pointer;">&times;</button>
    </div>
    <form method="POST" action="bookings.php" style="padding:1.25rem;">
      <input type="hidden" name="action" value="confirm_overtime_price">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="booking_id" id="modalBookingId" value="">

      <div style="background:var(--bg-secondary);padding:1rem;border-radius:8px;margin-bottom:1rem;font-size:0.85rem;">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;margin-bottom:0.5rem;">
          <div><strong style="color:var(--text-muted);">Booking:</strong> #<span id="modalBookingNum"></span></div>
          <div><strong style="color:var(--text-muted);">Worker Rate:</strong> ₱<span id="modalHourlyRate"></span>/hr</div>
          <div><strong style="color:var(--text-muted);">Customer:</strong> <span id="modalCustomer"></span></div>
          <div><strong style="color:var(--text-muted);">Worker:</strong> <span id="modalWorker"></span></div>
        </div>
        <div style="padding-top:0.5rem;border-top:1px solid var(--border);color:var(--text-secondary);">
          <div>Started: <span id="modalStartedAt"></span></div>
          <div>Completed: <span id="modalCompletedAt"></span></div>
          <div style="color:#F59E0B;font-weight:700;margin-top:2px;">Actual Duration: <span id="modalActualHours"></span> hours (&gt;12h Flagged)</div>
        </div>
      </div>

      <div style="margin-bottom:1rem;">
        <label style="display:block;font-size:0.85rem;font-weight:600;margin-bottom:4px;">Billable Hours to Charge (Max Cap: 8.0 hrs standard):</label>
        <input type="number" step="0.5" min="0.5" max="24" name="confirmed_hours" id="modalHoursInput" class="form-control" required style="width:100%;" oninput="recalcPrice()">
        <small style="color:var(--text-muted);font-size:0.75rem;">Adjust hours if the worker took breaks or customer agreed on extended work.</small>
      </div>

      <div style="margin-bottom:1rem;">
        <label style="display:block;font-size:0.85rem;font-weight:600;margin-bottom:4px;">Confirmed Total Price (₱):</label>
        <input type="number" step="0.01" min="0" name="confirmed_price" id="modalPriceInput" class="form-control" required style="width:100%;">
      </div>

      <div style="margin-bottom:1.25rem;">
        <label style="display:block;font-size:0.85rem;font-weight:600;margin-bottom:4px;">Admin Audit Notes / Justification:</label>
        <textarea name="admin_notes" id="modalNotes" class="form-control" rows="2" placeholder="e.g. Confirmed 8 hours standard cap with customer." required style="width:100%;"></textarea>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:0.75rem;">
        <button type="button" class="btn btn-ghost" onclick="closeOvertimeModal()">Cancel</button>
        <button type="submit" class="btn btn-primary">Confirm & Finalize Billing</button>
      </div>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
