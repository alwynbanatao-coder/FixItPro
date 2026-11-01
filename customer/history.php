<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_CUSTOMER);
$user = getCurrentUser();
$pdo  = getDB();

$page  = max(1, (int)($_GET['page'] ?? 1));
$limit = ITEMS_PER_PAGE;
$offset = ($page - 1) * $limit;

$total = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE customer_id=?');
$total->execute([$user['id']]);
$totalCount = (int)$total->fetchColumn();
$totalPages = ceil($totalCount / $limit);

$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS worker_name, u.phone AS worker_phone
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    WHERE b.customer_id = ?
    ORDER BY b.created_at DESC
    LIMIT ? OFFSET ?
");
$stmt->execute([$user['id'], $limit, $offset]);
$bookings = $stmt->fetchAll();

// Pre-fetch reviewed booking IDs in bulk — avoids N+1 query in the loop below
$reviewedBookingIds = [];
$bookingActivity = [];
if ($bookings) {
    $bIds = array_column($bookings, 'id');
    $ph   = implode(',', array_fill(0, count($bIds), '?'));
    $rvStmt = $pdo->prepare("SELECT booking_id FROM reviews WHERE booking_id IN ($ph)");
    $rvStmt->execute($bIds);
    $reviewedBookingIds = $rvStmt->fetchAll(PDO::FETCH_COLUMN);
    $activityStmt = $pdo->prepare("SELECT booking_id,from_status,to_status,actor_role,reason,created_at FROM booking_status_history WHERE booking_id IN ($ph) ORDER BY created_at DESC");
    $activityStmt->execute($bIds);
    foreach ($activityStmt->fetchAll() as $event) {
      $bookingActivity[$event['booking_id']][] = $event;
    }

    $compStmt = $pdo->prepare("SELECT id, booking_id, complainant_id, against_id, subject, complaint_type, description, status, customer_reply, customer_replied_at FROM complaints WHERE booking_id IN ($ph)");
    $compStmt->execute($bIds);
    $bookingComplaints = [];
    foreach ($compStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $bookingComplaints[$c['booking_id']] = $c;
    }
}

$pageTitle = 'Booking History';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>Booking History</h1><p>All your past and current bookings.</p></div>
  <a href="<?= BASE_URL ?>/customer/book.php" class="btn btn-primary">+ Book Again</a>
</div>

<?php $flash = getFlash('success'); if ($flash): ?>
<div class="alert alert-success"><?= e($flash) ?></div>
<?php endif; ?>
<?php $errFlash = getFlash('error'); if ($errFlash): ?>
<div class="alert alert-danger"><?= e($errFlash) ?></div>
<?php endif; ?>

<?php if (empty($bookings)): ?>
<div class="empty-state card">
  <div class="empty-state-icon"><?= svgIcon('clipboard', 36) ?></div>
  <h3 class="empty-state-title">No bookings yet</h3>
  <p class="empty-state-text">Book your first skilled worker today!</p>
  <a href="<?= BASE_URL ?>/customer/book.php" class="btn btn-primary">Book a Service</a>
</div>
<?php else: ?>
<div class="table-wrapper">
  <table class="table-adaptive-cards">
    <thead>
      <tr>
        <th>#</th>
        <th>Service</th>
        <th>Worker</th>
        <th>Scheduled</th>
        <th>Status</th>
        <th>Amount</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($bookings as $b): ?>
      <tr id="booking-<?= (int)$b['id'] ?>">
        <td data-label="Booking ID" style="color:var(--text-muted);font-size:.8rem">#<?= $b['id'] ?></td>
        <td data-label="Service">
          <div style="display:flex;align-items:center;gap:.5rem">
            <span><?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 18) ?></span>
            <span style="font-weight:600"><?= e($b['cat_name']) ?></span>
          </div>
        </td>
        <td data-label="Worker">
            <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= $b['worker_id'] ?>" style="font-weight:600; text-decoration:none; color:var(--text-primary);" onmouseover="this.style.textDecoration='underline'" onmouseout="this.style.textDecoration='none'">
                <?= e($b['worker_name']) ?>
            </a>
        </td>
        <td data-label="Scheduled" style="font-size:.875rem">
            <?= date('M d, Y g:i A', strtotime($b['scheduled_at'])) ?>
        </td>
        <td data-label="Status">
            <span data-status="<?= $b['status'] ?>">
            <?= $b['status'] === 'pending' && !empty($b['is_advance_booking']) ? 'Pending Worker Confirmation' : ucwords(str_replace('_', ' ', $b['status'])) ?>
            </span>
          <?php if ($b['status'] === 'accepted'): ?><small style="display:block;color:var(--text-muted);margin-top:.2rem"><?= empty($b['travel_started_at']) ? 'Worker confirmed. Travel has not started.' : 'Worker has started travelling.' ?></small><?php endif; ?>
          <?php if ($b['status'] === 'pending' && !empty($b['is_advance_booking'])): ?><small style="display:block;color:var(--text-muted);margin-top:.2rem">Worker was offline when requested</small><?php endif; ?>
          <?php if (!empty($bookingComplaints[$b['id']])): 
            $c = $bookingComplaints[$b['id']];
          ?>
            <div style="margin-top:6px;padding:6px 8px;border-radius:6px;background:rgba(239,68,68,0.08);border:1px solid rgba(239,68,68,0.3);font-size:0.75rem;max-width:240px;">
              <div style="font-weight:700;color:#EF4444;display:flex;align-items:center;justify-content:space-between;gap:4px;">
                <span>Dispute: <?= ucfirst($c['complaint_type']) ?></span>
                <span class="badge" style="font-size:0.6rem;background:#EF4444;color:#fff;"><?= ucfirst(str_replace('_',' ',$c['status'])) ?></span>
              </div>
              <div style="color:var(--text-secondary);margin:3px 0;font-size:0.72rem;"><?= e(substr($c['subject'], 0, 40)) ?></div>
              <?php if (!empty($c['customer_reply'])): ?>
                <div style="color:var(--color-primary);font-size:0.7rem;background:var(--bg-secondary);padding:4px 6px;border-radius:4px;margin-top:4px;">
                  <strong>Your Statement:</strong> <?= e($c['customer_reply']) ?>
                </div>
              <?php elseif ($c['against_id'] == $user['id'] && in_array($c['status'], ['open','under_review'], true)): ?>
                <div id="complaintReplyError<?= (int)$c['id'] ?>" class="alert alert-danger" role="alert" style="display:none;margin:.5rem 0;font-size:.75rem;padding:.5rem;"></div>
                <form method="POST" action="<?= BASE_URL ?>/api/complaints.php" style="margin-top:6px;display:flex;gap:4px;" onsubmit="
                  event.preventDefault();
                  const form = this;
                  const replyInput = form.querySelector('input[name=reply]');
                  const submitButton = form.querySelector('button[type=submit]');
                  const errorBox = document.getElementById('complaintReplyError<?= (int)$c['id'] ?>');
                  const replyText = replyInput.value.trim();
                  const restoreReplyForm = message => {
                    errorBox.textContent = message;
                    errorBox.style.display = 'block';
                    submitButton.disabled = false;
                    submitButton.textContent = 'Reply';
                    form.removeAttribute('aria-busy');
                  };
                  if (replyText.length < 5) {
                    restoreReplyForm('Please provide at least 5 characters in your statement.');
                    return;
                  }
                  errorBox.style.display = 'none';
                  submitButton.disabled = true;
                  submitButton.textContent = 'Submitting…';
                  form.setAttribute('aria-busy', 'true');
                  const fd = new FormData(form);
                  fetch(form.action, { method: 'POST', body: fd })
                    .then(r => {
                      if (!r.ok) throw new Error('The server could not confirm your reply.');
                      return r.json();
                    })
                    .then(res => {
                      if (res.success) {
                        location.reload();
                        return;
                      }
                      restoreReplyForm(res.error || 'Failed to submit statement.');
                    })
                    .catch(() => {
                      restoreReplyForm('We could not confirm whether your reply was submitted. Refresh this page to check before trying again.');
                    });
                ">
                  <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                  <input type="hidden" name="action" value="reply">
                  <input type="hidden" name="complaint_id" value="<?= (int)$c['id'] ?>">
                  <input type="text" name="reply" aria-label="Your complaint reply" placeholder="Your reply/statement..." required style="flex:1;font-size:0.72rem;padding:3px 6px;border-radius:4px;border:1px solid var(--border);background:var(--bg-secondary);color:var(--text-primary);">
                  <button type="submit" class="btn btn-primary btn-sm" style="font-size:0.7rem;padding:2px 8px;">Reply</button>
                </form>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </td>
        <td data-label="Amount">
          <?php if ($b['status'] === 'completed' && !empty($b['requires_admin_review'])): ?>
            <span class="badge" style="background:rgba(245,158,11,0.15);color:#D97706;border:1px solid rgba(245,158,11,0.4);font-size:0.75rem;padding:3px 6px;">Pending Admin Review</span>
            <small style="display:block;color:var(--text-muted);font-size:0.7rem;margin-top:2px;">Overtime confirmation in progress</small>
          <?php else: ?>
            <?= $b['total_price'] !== null ? '₱' . number_format($b['total_price'], 2) : ($b['estimated_labor_cost'] !== null ? 'Est. ₱' . number_format($b['estimated_labor_cost'], 2) : '—') ?>
          <?php endif; ?>
        </td>
        <td data-label="Actions">
          <?php if ($b['estimated_duration_hours'] !== null): ?><small>Estimated work: <?= (int)$b['estimated_duration_hours'] ?> hrs</small><?php endif; ?>
          <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
            <?php if (!empty($bookingActivity[$b['id']])): ?>
            <details>
              <summary style="cursor:pointer;color:var(--color-primary);font-size:.8rem">Activity (<?= count($bookingActivity[$b['id']]) ?>)</summary>
              <ol style="padding-left:1.25rem;margin:.5rem 0;min-width:190px">
                <?php foreach (array_reverse($bookingActivity[$b['id']]) as $event): ?>
                <li style="font-size:.75rem;margin:.35rem 0">
                  <strong><?= e(ucwords(str_replace('_', ' ', $event['to_status']))) ?></strong>
                  <span style="display:block;color:var(--text-muted)"><?= e(date('M d, Y g:i A', strtotime($event['created_at']))) ?> · <?= e(ucfirst($event['actor_role'])) ?></span>
                  <?php if ($event['reason']): ?><span style="display:block;color:var(--text-secondary)"><?= e($event['reason']) ?></span><?php endif; ?>
                </li>
                <?php endforeach; ?>
              </ol>
            </details>
            <?php endif; ?>
            <?php if ($b['status'] === 'completed'): ?>
            <?php if (!empty($b['proof_image'])): ?>
            <button type="button" onclick="viewImage('<?= e(BASE_URL . '/api/serve_document.php?type=proof&id=' . (int)$b['id']) ?>', 'Photo Proof - Job #<?= (int)$b['id'] ?>')" class="btn btn-sm btn-ghost" style="display:inline-flex;align-items:center;gap:4px;color:var(--text-secondary);border:1px solid var(--border);" aria-label="View Photo Proof of Completion" data-tooltip="View Proof">
                <?= svgIcon('camera', 14) ?> Proof
            </button>
            <?php endif; ?>
            <?php
            if (!in_array($b['id'], $reviewedBookingIds)):
            ?>
            <a href="<?= BASE_URL ?>/customer/reviews.php?booking_id=<?= $b['id'] ?>" class="btn btn-sm btn-primary" style="display:inline-flex;align-items:center;gap:4px;"><?= svgIcon('star', 14) ?> Rate & Review</a>
            <?php endif; ?>
            <?php endif; ?>
            <?php if (in_array($b['status'], ['accepted', 'completed', 'cancelled', 'declined'], true)): ?>
            <button type="button" onclick="fileComplaint(<?= $b['id'] ?>, '<?= e(addslashes($b['cat_name'])) ?>')" class="btn btn-sm btn-ghost" style="display:inline-flex;align-items:center;gap:4px;color:var(--color-danger);border:1px solid var(--border);" title="Report an issue or file a dispute">
                <?= svgIcon('alert', 14) ?> Report
            </button>
            <?php endif; ?>
            <?php if ($b['status'] === 'pending'): ?>
            <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;">
              <input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <button type="submit" class="btn btn-sm btn-danger" data-confirm-danger="This will cancel your service request for <?= e($b['cat_name']) ?> and notify the worker that you are no longer proceeding. This cannot be undone." data-confirm-word="CANCEL">Cancel</button>
            </form>
            <?php elseif (in_array($b['status'], ['accepted', 'arrived', 'in_progress'], true)): ?>
            <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= $b['id'] ?>" class="btn btn-sm btn-primary" style="display:inline-flex;align-items:center;gap:4px;"><?= svgIcon('map', 14) ?> Booking Tracking</a>
            <?php if (empty($b['travel_started_at'])): ?><small style="color:var(--text-muted);max-width:160px">Precise GPS starts only when the worker selects Start Travelling.</small><?php endif; ?>
            <?php if ($b['status'] === 'accepted'): ?>
            <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;">
              <input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <button type="submit" class="btn btn-sm btn-danger" data-confirm-danger="This will cancel an accepted booking for <?= e($b['cat_name']) ?> and could disrupt the worker's schedule. This cannot be undone." data-confirm-word="CANCEL">Cancel</button>
            </form>
            <?php endif; ?>
            <?php elseif ($b['status'] === 'reschedule_requested'): ?>
            <div style="display:flex;flex-direction:column;gap:4px;">
                <small style="color:var(--text-secondary)">Your original appointment remains reserved until you accept a new time.</small>
                <?php if (!empty($b['proposal_expires_at'])): ?><small>Respond by <?= e(date('M d, Y g:i A', strtotime($b['proposal_expires_at']))) ?> (Asia/Manila)</small><?php endif; ?>
                <span style="font-size:0.75rem;color:var(--color-warning);">Proposed: <?= date('M d, Y g:i A', strtotime($b['proposed_time'])) ?></span>
                <div style="display:flex;gap:4px;">
                    <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;">
                      <input type="hidden" name="action" value="accept_reschedule"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                      <button type="submit" class="btn btn-sm btn-secondary" style="padding:0.2rem 0.5rem;display:inline-flex;align-items:center;gap:4px;" title="Availability is rechecked when you accept."><?= svgIcon('checkmark', 14) ?> Accept (recheck availability)</button>
                    </form>
                    <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;">
                      <input type="hidden" name="action" value="reject_reschedule"><input type="hidden" name="id" value="<?= $b['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                      <button type="submit" class="btn btn-sm btn-danger" style="padding:0.2rem 0.5rem;display:inline-flex;align-items:center;gap:4px;" data-confirm-danger="Reject this tentative time? The original appointment will remain reserved." data-confirm-word="REJECT"><?= svgIcon('x-mark', 14) ?> Reject proposal</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<!-- Pagination -->
<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-top:1.5rem">
  <?php for ($i = 1; $i <= $totalPages; $i++): ?>
  <a href="?page=<?= $i ?>" class="btn btn-sm <?= $i===$page ? 'btn-primary' : 'btn-ghost' ?>"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
