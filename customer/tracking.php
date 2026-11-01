<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_CUSTOMER);
$user = getCurrentUser();
$pdo  = getDB();

$bookingId = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS worker_name, u.phone AS worker_phone,
           u.is_active AS worker_active,
           COALESCE(
               (SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id = u.id AND r.is_hidden = 0),
               wp.avg_rating,
               0.00
           ) AS avg_rating,
           b.hourly_rate_snapshot AS hourly_rate
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    JOIN worker_profiles wp ON wp.user_id = u.id
    WHERE b.id = ? AND b.customer_id = ?
");
$stmt->execute([$bookingId, $user['id']]);
$booking = $stmt->fetch();

$trackingEligible = false;
$manualArrivalRequest = null;
$arrivalRequestState = '';
if ($booking) {
  $arrivalStateStmt = $pdo->prepare('SELECT id,status FROM booking_arrival_requests WHERE booking_id=? ORDER BY id DESC LIMIT 1');
  $arrivalStateStmt->execute([$bookingId]);
  $arrivalState = $arrivalStateStmt->fetch();
  $arrivalRequestState = $arrivalState ? $arrivalState['id'] . ':' . $arrivalState['status'] : '';
  $trackingEligible = $booking['status'] === 'accepted'
    && !empty($booking['travel_started_at'])
    && !empty($booking['travel_started_at_ms'])
    && empty($booking['proposed_time'])
    && (bool)$booking['worker_active'];
  if ($trackingEligible) {
    $requestStmt = $pdo->prepare("SELECT id, reason, gps_failure_details, requested_at FROM booking_arrival_requests WHERE booking_id=? AND status='pending' ORDER BY requested_at DESC LIMIT 1");
    $requestStmt->execute([$bookingId]);
    $manualArrivalRequest = $requestStmt->fetch() ?: null;
  }
}

$pageTitle = 'Track Worker';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('map', 28) ?> Track Worker</h1>
    <p><?= $booking && $trackingEligible ? 'Booking-specific travel tracking for Booking #' . $bookingId : 'Booking location status' ?></p>
  </div>
  <?php if ($booking): ?>
  <span id="bookingStatusBadge" data-status="<?= $booking['status'] ?>"><?= ucwords(str_replace('_', ' ', $booking['status'])) ?></span>
  <?php endif; ?>
</div>

<?php if (!$booking): ?>
<div class="card" style="text-align:center;padding:4rem 2rem;margin-top:2rem;">
  <div style="font-size:4rem;margin-bottom:1rem;color:var(--color-primary);"><?= svgIcon('pin', 64) ?></div>
  <h2 style="margin-bottom:0.5rem">No Active Bookings</h2>
  <p style="color:var(--text-muted);margin-bottom:1.5rem">You don't have any active bookings to track right now.</p>
  <a href="<?= BASE_URL ?>/customer/book.php" class="btn btn-primary">Book a Service</a>
</div>
<?php elseif (!$trackingEligible): ?>
<div class="card" style="max-width:720px;margin:2rem auto;padding:2rem;text-align:center">
  <h2 id="trackingStatusHeading"><?= $booking['status'] === 'pending'
      ? 'Waiting for Worker Confirmation'
      : ($booking['status'] === 'accepted'
          ? 'Waiting for Worker to Start Travelling'
          : ($booking['status'] === 'arrived'
              ? (($booking['arrival_method'] ?? null) === 'manual' ? 'Arrival Recorded Manually' : 'Worker Has Arrived')
              : ($booking['status'] === 'in_progress' ? 'Service in Progress' : ($booking['status'] === 'completed' ? 'Job Completed' : 'Live Tracking Ended')))) ?></h2>
  <?php
    $progressMilestones = [
      'accepted' => ['label' => 'Worker Confirmed', 'step' => 1],
      'arrived' => ['label' => 'Arrived', 'step' => 2],
      'in_progress' => ['label' => 'In Progress', 'step' => 3],
      'completed' => ['label' => 'Completed', 'step' => 4],
    ];
    $progressStep = $progressMilestones[$booking['status']]['step'] ?? 0;
    $progressFillWidths = [
      1 => '0px',
      2 => 'calc(33.333% - 13.333px)',
      3 => 'calc(66.667% - 26.667px)',
      4 => 'calc(100% - 40px)',
    ];
  ?>
  <?php if ($progressStep > 0): ?>
  <style>
    .tracking-progress {
      display:flex;align-items:flex-start;justify-content:space-between;position:relative;
      margin:1.75rem .25rem 1.5rem;
    }
    .tracking-progress-track,.tracking-progress-fill {
      position:absolute;top:14px;left:20px;height:3px;
    }
    .tracking-progress-track {right:20px;background:var(--border)}
    .tracking-progress-fill {z-index:1;background:var(--color-primary);transition:width .35s ease}
    .tracking-progress-step {
      position:relative;z-index:2;display:flex;flex:1;flex-direction:column;align-items:center;
      gap:.4rem;text-align:center;min-width:0;
    }
    .tracking-progress-circle {
      display:flex;align-items:center;justify-content:center;width:30px;height:30px;flex-shrink:0;
      border:2px solid var(--border);border-radius:50%;background:var(--bg-card);
      color:var(--text-muted);font-size:.78rem;font-weight:700;
    }
    .tracking-progress-step.is-done .tracking-progress-circle {
      border-color:#10B981;background:#10B981;color:#fff;
    }
    .tracking-progress-step.is-current .tracking-progress-circle {
      border-color:var(--color-primary);background:var(--color-primary);color:#fff;
      box-shadow:0 0 0 5px rgba(234,88,12,.18);
    }
    .tracking-progress-label {font-size:.72rem;font-weight:600;color:var(--text-muted)}
    .tracking-progress-step.is-done .tracking-progress-label {color:var(--text-primary)}
    .tracking-progress-step.is-current .tracking-progress-label {color:var(--color-primary);font-weight:700}
    @media(max-width:520px) {
      .tracking-progress-label {font-size:.63rem}
      .tracking-progress {margin-left:-.25rem;margin-right:-.25rem}
    }
  </style>
  <div class="tracking-progress" id="trackingProgress" role="list" aria-label="Booking progress">
    <div class="tracking-progress-track" aria-hidden="true"></div>
    <div class="tracking-progress-fill" id="trackingProgressFill"
         style="width:<?= $progressFillWidths[$progressStep] ?>" aria-hidden="true"></div>
    <?php foreach ($progressMilestones as $statusKey => $milestone): ?>
    <div class="tracking-progress-step <?= $progressStep > $milestone['step'] ? 'is-done' : ($progressStep === $milestone['step'] ? 'is-current' : '') ?>"
         data-progress-step="<?= $milestone['step'] ?>" role="listitem" <?= $progressStep === $milestone['step'] ? 'aria-current="step"' : '' ?>>
      <span class="tracking-progress-circle"><?= $progressStep > $milestone['step'] ? '✓' : $milestone['step'] ?></span>
      <span class="tracking-progress-label"><?= e($milestone['label']) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <p id="progressRefreshStatus" role="status" aria-live="polite" style="font-size:.8rem;color:var(--text-muted);min-height:1.2em"></p>
  <?php endif; ?>
  <p id="trackingStatusDescription" style="color:var(--text-muted)">
    <?= $booking['status'] === 'pending'
        ? 'The worker must accept this request. Acceptance alone does not share live GPS.'
        : ($booking['status'] === 'accepted'
            ? 'The worker must explicitly select Start Travelling before precise location is shared. Live tracking ends at arrival or when the booking otherwise leaves the accepted travel state.'
            : ($booking['status'] === 'arrived'
                ? ((($booking['arrival_method'] ?? null) === 'manual')
                    ? 'Arrival was recorded manually and was not GPS-verified. Live tracking has ended.'
                    : 'The worker has arrived. Live tracking has ended.')
                : ($booking['status'] === 'in_progress'
                    ? 'The worker has started the service.'
                    : ($booking['status'] === 'completed'
                        ? 'The service has been completed.'
                        : 'Precise live location is unavailable after cancellation, rescheduling, or account suspension.')))) ?>
  </p>
  <p id="waitingStatus" role="status" aria-live="polite"></p>
  <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-primary">Back to Booking History</a>
</div>
<?php if ($booking['status'] === 'accepted'): ?>
<script>
let waitingStatusTimer = null;
let waitingStatusFailures = 0;
let waitingStatusController = null;
const waitingStatusPoll = async () => {
  const controller = new AbortController();
  waitingStatusController = controller;
  const timeoutId = setTimeout(() => controller.abort(), 12000);
  try {
    const response = await fetch('<?= BASE_URL ?>/api/booking_status.php?id=<?= (int)$bookingId ?>', {
      cache: 'no-store',
      signal: controller.signal
    });
    const status = await response.json();
    if (!response.ok || !status.success) throw new Error(status.error || 'Status update failed.');
    waitingStatusFailures = 0;
    if (response.ok && status.success && (status.status !== 'accepted' || status.travel_started_at)) {
      location.reload();
      return;
    }
  } catch (error) {
    waitingStatusFailures++;
  } finally {
    clearTimeout(timeoutId);
    if (waitingStatusController === controller) waitingStatusController = null;
  }
  const waitingStatus = document.getElementById('waitingStatus');
  if (waitingStatusFailures >= 5) {
    if (waitingStatus) waitingStatus.textContent = 'Booking status could not be refreshed. Reload this page to retry.';
    return;
  }
  waitingStatusTimer = setTimeout(waitingStatusPoll, Math.min(10000 * (2 ** waitingStatusFailures), 60000));
};
waitingStatusTimer = setTimeout(waitingStatusPoll, 10000);
window.addEventListener('pagehide', () => {
  clearTimeout(waitingStatusTimer);
  if (waitingStatusController) waitingStatusController.abort();
}, { once: true });
</script>
<?php elseif (in_array($booking['status'], ['arrived', 'in_progress'], true)): ?>
<script>
let progressPollTimer = null;
let progressPollInFlight = false;
let progressPollFailures = 0;
let progressPollingStopped = false;
let progressPollController = null;
const progressBookingId = <?= (int)$bookingId ?>;
const progressSteps = { accepted: 1, arrived: 2, in_progress: 3, completed: 4 };
let displayedProgressStatus = <?= json_encode($booking['status']) ?>;

function renderBookingProgress(status) {
  const step = progressSteps[status];
  if (!step) return;
  const progress = document.getElementById('trackingProgress');
  const fill = document.getElementById('trackingProgressFill');
  if (!progress || !fill) return;
  fill.style.width = ({
    1: '0px',
    2: 'calc(33.333% - 13.333px)',
    3: 'calc(66.667% - 26.667px)',
    4: 'calc(100% - 40px)',
  })[step];
  progress.querySelectorAll('[data-progress-step]').forEach((item) => {
    const itemStep = Number(item.dataset.progressStep);
    item.classList.toggle('is-done', step > itemStep);
    item.classList.toggle('is-current', step === itemStep);
    if (step === itemStep) item.setAttribute('aria-current', 'step');
    else item.removeAttribute('aria-current');
    const circle = item.querySelector('.tracking-progress-circle');
    if (circle) circle.textContent = step > itemStep ? '✓' : String(itemStep);
  });
  const heading = document.getElementById('trackingStatusHeading');
  const description = document.getElementById('trackingStatusDescription');
  const statusBadge = document.getElementById('bookingStatusBadge');
  const statusContent = {
    in_progress: ['Service in Progress', 'The worker has started the service.'],
    completed: ['Job Completed', 'The service has been completed.'],
  }[status];
  if (heading && statusContent) heading.textContent = statusContent[0];
  if (description && statusContent) description.textContent = statusContent[1];
  if (statusBadge) {
    statusBadge.dataset.status = status;
    statusBadge.textContent = status.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
  }
}

async function pollProgressStatus() {
  if (progressPollingStopped || progressPollInFlight || document.hidden) return;
  progressPollInFlight = true;
  progressPollController = new AbortController();
  const timeoutId = setTimeout(() => progressPollController?.abort(), 12000);
  try {
    const response = await fetch('<?= BASE_URL ?>/api/booking_status.php?id=' + progressBookingId, {
      cache: 'no-store',
      signal: progressPollController.signal
    });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.error || 'Status update failed.');
    progressPollFailures = 0;
    if (progressSteps[result.status]) {
      renderBookingProgress(result.status);
      if (result.status !== displayedProgressStatus) {
        displayedProgressStatus = result.status;
        const statusNames = { accepted: 'Worker confirmed', arrived: 'Arrived', in_progress: 'In progress', completed: 'Completed' };
        const message = document.getElementById('progressRefreshStatus');
        if (message) message.textContent = 'Booking progress updated: ' + statusNames[result.status] + '.';
      }
      if (result.status !== 'arrived' && result.status !== 'in_progress' && result.status !== 'completed') {
        location.reload();
        return;
      }
      if (result.status === 'completed') progressPollingStopped = true;
    } else {
      location.reload();
      return;
    }
  } catch (error) {
    progressPollFailures++;
    const message = document.getElementById('progressRefreshStatus');
    if (message && progressPollFailures >= 3) message.textContent = 'Progress refresh is unavailable. It will retry automatically.';
  } finally {
    clearTimeout(timeoutId);
    progressPollController = null;
    progressPollInFlight = false;
    if (!progressPollingStopped && !document.hidden) {
      progressPollTimer = setTimeout(pollProgressStatus, Math.min(8000 * (2 ** progressPollFailures), 60000));
    }
  }
}

progressPollTimer = setTimeout(pollProgressStatus, 1000);
document.addEventListener('visibilitychange', () => {
  if (!document.hidden) {
    clearTimeout(progressPollTimer);
    pollProgressStatus();
  }
});
window.addEventListener('pagehide', () => {
  clearTimeout(progressPollTimer);
  if (progressPollController) progressPollController.abort();
}, { once: true });
</script>
<?php endif; ?>
<?php else: ?>

<?php if ($manualArrivalRequest): ?>
<div class="card" style="margin:0 auto 1rem;max-width:900px;padding:1rem">
  <h3>Manual arrival confirmation requested</h3>
  <p><strong>Worker's reason:</strong> <?= e($manualArrivalRequest['reason']) ?></p>
  <p><strong>GPS failure details:</strong> <?= e($manualArrivalRequest['gps_failure_details']) ?></p>
  <p>Confirm only if the worker has arrived. Approval marks this as manually confirmed, not GPS-verified.</p>
  <?php foreach (['approve_manual_arrival' => 'Confirm arrival', 'reject_manual_arrival' => 'Do not confirm'] as $action => $label): ?>
  <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline-block;margin:.25rem">
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <input type="hidden" name="id" value="<?= (int)$bookingId ?>">
    <input type="hidden" name="request_id" value="<?= (int)$manualArrivalRequest['id'] ?>">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="redirect_to" value="/customer/tracking.php?id=<?= (int)$bookingId ?>">
    <button type="submit" class="btn <?= $action === 'approve_manual_arrival' ? 'btn-primary' : 'btn-ghost' ?>" data-confirm="<?= $action === 'approve_manual_arrival' ? 'Confirm the worker is physically at your service address?' : 'Dispute this arrival request? The booking will remain accepted.' ?>"><?= e($label) ?></button>
  </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<style>
  .tracking-map-shell {
    position: relative;
    height: calc(100vh - 120px);
    min-height: 520px;
    margin: -1.5rem -2rem -2rem;
    overflow: hidden;
  }
  #trackMap { width: 100%; height: 100%; z-index: 1; }

  /* ── Uber/Grab Style Bottom Sheet ── */
  .tracking-bottom-sheet {
    position: absolute;
    bottom: 1.5rem;
    left: 50%;
    transform: translateX(-50%);
    width: min(580px, calc(100% - 2rem));
    max-height: calc(100% - 220px);
    overflow-y: auto;
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-xl, 20px);
    box-shadow: 0 12px 36px rgba(0, 0, 0, 0.16);
    z-index: 500;
    padding: 1.25rem 1.5rem;
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    transition: transform 0.3s ease;
  }

  .sheet-drag-handle {
    width: 36px;
    height: 4px;
    background: var(--border);
    border-radius: 999px;
    margin: 0 auto 0.85rem;
  }

  .sheet-worker-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding-bottom: 1rem;
    border-bottom: 1px solid var(--border);
  }

  /* ── Animated Stepper Milestone Bar ── */
  .milestone-stepper {
    display: flex;
    align-items: center;
    justify-content: space-between;
    position: relative;
    margin: 1.25rem 0 1rem;
  }
  .milestone-track {
    position: absolute;
    top: 14px;
    left: 20px;
    right: 20px;
    height: 3px;
    background: var(--border);
    z-index: 1;
  }
  .milestone-track-progress {
    position: absolute;
    top: 14px;
    left: 20px;
    height: 3px;
    background: var(--color-primary);
    z-index: 2;
    transition: width 0.4s ease;
  }
  .milestone-step {
    position: relative;
    z-index: 3;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 0.35rem;
    text-align: center;
    flex: 1;
  }
  .milestone-circle {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    background: var(--bg-card);
    border: 2px solid var(--border);
    color: var(--text-muted);
    font-size: 0.75rem;
    font-weight: 700;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: all 0.3s ease;
  }
  .milestone-step.done .milestone-circle {
    background: #10B981;
    border-color: #10B981;
    color: #fff;
  }
  .milestone-step.active .milestone-circle {
    background: var(--color-primary);
    border-color: var(--color-primary);
    color: #fff;
    box-shadow: 0 0 0 6px rgba(234, 88, 12, 0.25);
    animation: pulseRing 1.8s infinite;
  }
  .milestone-step .milestone-text {
    font-size: 0.72rem;
    font-weight: 600;
    color: var(--text-muted);
    letter-spacing: 0.01em;
  }
  .milestone-step.active .milestone-text {
    color: var(--color-primary);
    font-weight: 700;
  }
  .milestone-step.done .milestone-text {
    color: var(--text-primary);
  }

  @keyframes pulseRing {
    0%   { box-shadow: 0 0 0 0 rgba(234, 88, 12, 0.45); }
    70%  { box-shadow: 0 0 0 10px rgba(234, 88, 12, 0); }
    100% { box-shadow: 0 0 0 0 rgba(234, 88, 12, 0); }
  }
  @keyframes pulse-glow {
    0%   { box-shadow: 0 0 12px rgba(16,185,129,.6), 0 0 0 0 rgba(16,185,129,.4); }
    70%  { box-shadow: 0 0 12px rgba(16,185,129,.6), 0 0 0 10px rgba(16,185,129,0); }
    100% { box-shadow: 0 0 12px rgba(16,185,129,.6), 0 0 0 0 rgba(16,185,129,0); }
  }
  @keyframes pulse-glow-stale {
    0%   { box-shadow: 0 0 12px rgba(245,158,11,.5), 0 0 0 0 rgba(245,158,11,.3); }
    70%  { box-shadow: 0 0 12px rgba(245,158,11,.5), 0 0 0 8px rgba(245,158,11,0); }
    100% { box-shadow: 0 0 12px rgba(245,158,11,.5), 0 0 0 0 rgba(245,158,11,0); }
  }

  .tracking-live-badge {
    position: absolute;
    top: 1rem;
    left: 1rem;
    z-index: 500;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 700;
    letter-spacing: 0.03em;
    background: var(--bg-card);
    border: 1px solid var(--border);
    box-shadow: var(--shadow-md);
    color: var(--text-muted);
    transition: all 0.3s ease;
  }
  .tracking-live-badge.live {
    color: #10B981;
    border-color: rgba(16,185,129,0.3);
  }
  .tracking-live-badge.stale {
    color: #F59E0B;
    border-color: rgba(245,158,11,0.3);
  }
  .tracking-live-badge .pulse-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: currentColor;
    animation: pulseRing 1.8s infinite;
  }

  .recenter-btn-float {
    position: absolute;
    top: 1rem;
    right: 1rem;
    z-index: 500;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--text-primary);
    box-shadow: var(--shadow-md);
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.2s ease;
  }
  .recenter-btn-float:hover {
    background: var(--bg-card-hover, var(--bg-secondary));
    transform: scale(1.05);
  }

  @media (max-width: 768px) {
    .tracking-map-shell {
      height: calc(100vh - 120px);
      min-height: 480px;
      margin: -1rem -1rem -1rem;
    }
    .tracking-bottom-sheet {
      bottom: calc(64px + env(safe-area-inset-bottom, 0) + 0.75rem);
      width: calc(100% - 1.25rem);
      padding: 1rem 1.15rem;
      border-radius: 18px;
    }
  }
</style>

<div class="tracking-map-shell">
  <div id="trackMap" class="skeleton"></div>

  <!-- Live status badge -->
  <div class="tracking-live-badge" id="liveBadge">
    <span class="pulse-dot"></span>
    <span id="liveBadgeText">Connecting…</span>
  </div>

  <!-- Recenter floating control -->
  <button class="recenter-btn-float" id="recenterMap" type="button" aria-label="Recenter live map" title="Recenter on worker and address">
    <?= svgIcon('target', 20) ?>
  </button>

  <!-- Uber/Grab Style Slide-Up Bottom Sheet -->
  <div class="tracking-bottom-sheet card-glass">
    <div class="sheet-drag-handle"></div>

    <!-- Worker Profile & Quick Action Row -->
    <div class="sheet-worker-header">
      <div style="display:flex;align-items:center;gap:0.85rem;">
        <div style="width:46px;height:46px;border-radius:50%;background:var(--color-primary-subtle, rgba(234,88,12,0.1));border:2px solid var(--color-primary);color:var(--color-primary);font-size:1.2rem;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
          <?= strtoupper(substr($booking['worker_name'], 0, 1)) ?>
        </div>
        <div>
          <div style="font-weight:700;font-size:1rem;color:var(--text-primary);display:flex;align-items:center;gap:6px;">
            <?= e($booking['worker_name']) ?>
            <span style="font-size:0.75rem;color:#F59E0B;font-weight:600;display:inline-flex;align-items:center;gap:2px;">
              <?= number_format((float)$booking['avg_rating'], 1) ?> <?= svgIcon('star', 12) ?>
            </span>
          </div>
          <div style="font-size:0.8rem;color:var(--text-muted);margin-top:2px;display:flex;align-items:center;gap:6px;">
            <span><?= getCategoryIconSvg($booking['cat_icon'] ?? $booking['cat_name'], 14) ?> <?= e($booking['cat_name']) ?></span>
            <span>•</span>
            <span style="color:var(--color-primary);font-weight:600;">Booking #<?= $bookingId ?></span>
          </div>
        </div>
      </div>

      <!-- Quick Action Buttons: Direct Call & In-App Chat -->
      <div style="display:flex;align-items:center;gap:0.5rem;flex-wrap:wrap;">
        <a href="tel:<?= e($booking['worker_phone'] ?? '') ?>" class="btn btn-ghost btn-sm" style="display:inline-flex;align-items:center;gap:5px;min-height:38px;">
          <?= svgIcon('phone', 15) ?> Call
        </a>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $bookingId ?>" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:5px;min-height:38px;">
          <?= svgIcon('message', 15) ?> Chat
        </a>
      </div>
    </div>

    <!-- Stepper Milestone Bar -->
    <?php
      $milestones = [
        'accepted'    => ['label' => 'On the Way', 'step' => 1],
        'arrived'     => ['label' => 'Arrived',    'step' => 2],
        'in_progress' => ['label' => 'In Progress','step' => 3],
        'completed'   => ['label' => 'Completed',  'step' => 4],
      ];
      $currentKey = $booking['status'];
      $currentStep = $milestones[$currentKey]['step'] ?? 1;
      $progressPct = max(0, min(100, (($currentStep - 1) / 3) * 100));
    ?>
    <div class="milestone-stepper" role="progressbar" aria-valuenow="<?= $currentStep ?>" aria-valuemin="1" aria-valuemax="4">
      <div class="milestone-track"></div>
      <div class="milestone-track-progress" style="width: calc(<?= $progressPct ?>% - 40px * <?= $progressPct / 100 ?>);"></div>

      <div class="milestone-step <?= $currentStep > 1 ? 'done' : ($currentStep === 1 ? 'active' : '') ?>">
        <div class="milestone-circle"><?= $currentStep > 1 ? svgIcon('checkmark', 14) : '1' ?></div>
        <span class="milestone-text">On the Way</span>
      </div>
      <div class="milestone-step <?= $currentStep > 2 ? 'done' : ($currentStep === 2 ? 'active' : '') ?>">
        <div class="milestone-circle"><?= $currentStep > 2 ? svgIcon('checkmark', 14) : '2' ?></div>
          <span class="milestone-text">Arrival reported</span>
      </div>
      <div class="milestone-step <?= $currentStep > 3 ? 'done' : ($currentStep === 3 ? 'active' : '') ?>">
        <div class="milestone-circle"><?= $currentStep > 3 ? svgIcon('checkmark', 14) : '3' ?></div>
        <span class="milestone-text">In Progress</span>
      </div>
      <div class="milestone-step <?= $currentStep === 4 ? 'done' : '' ?>">
        <div class="milestone-circle"><?= $currentStep === 4 ? svgIcon('checkmark', 14) : '4' ?></div>
        <span class="milestone-text">Completed</span>
      </div>
    </div>

    <!-- Travel distance / status detail -->
    <div style="background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);padding:0.75rem 1rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.75rem;">
      <div>
        <div style="font-size:0.72rem;text-transform:uppercase;color:var(--text-muted);font-weight:700;letter-spacing:0.04em;">
          <?= $currentKey === 'accepted' ? 'Worker Travel Location' : 'Current Job Status' ?>
        </div>
        <div style="display:flex;align-items:baseline;gap:0.5rem;margin-top:2px;flex-wrap:wrap;">
          <?php if ($currentKey === 'accepted'): ?>
            <span style="font-size:1.1rem;font-weight:800;color:var(--color-primary);" id="trackingState" role="status" aria-live="polite">Waiting for first location…</span>
            <span style="font-size:0.82rem;color:var(--text-secondary);font-weight:600;" id="distanceValue"><?= $booking['lat'] !== null && $booking['lng'] !== null ? 'Distance available when worker location arrives' : 'Destination coordinates unavailable' ?></span>
            <small id="trackingFreshness" role="status" style="flex-basis:100%;color:var(--text-secondary)">No fresh GPS update received yet.</small>
            <small id="trackingConnectionNote" role="status" style="flex-basis:100%;color:var(--text-secondary)">The worker must keep the booking page visible; background or locked-screen updates may be delayed.</small>
            <button id="customerTrackingRetry" type="button" class="btn btn-ghost btn-sm">Refresh location</button>
          <?php elseif ($currentKey === 'arrived'): ?>
            <span style="font-size:1.15rem;font-weight:700;color:#10B981;display:flex;align-items:center;gap:6px;">
              <?= svgIcon('pin', 18) ?> <?= ($booking['arrival_method'] ?? '') === 'gps' ? 'Arrival GPS-verified' : 'Arrival manually confirmed · not GPS-verified' ?>
            </span>
          <?php elseif ($currentKey === 'in_progress'): ?>
            <span style="font-size:1.15rem;font-weight:700;color:var(--color-primary);display:flex;align-items:center;gap:6px;">
              <?= svgIcon('wrench', 18) ?> Service in progress
            </span>
          <?php else: ?>
            <span style="font-size:1.15rem;font-weight:700;color:#10B981;">
              <?= svgIcon('checkmark', 18) ?> Job completed
            </span>
          <?php endif; ?>
        </div>
      </div>
      <div style="font-size:0.78rem;color:var(--text-muted);max-width:240px;text-align:right;">
        <?= e($booking['address']) ?>
      </div>
    </div>
  </div>
</div>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="<?= BASE_URL ?>/assets/js/customer_tracking.js?v=<?= filemtime(__DIR__ . '/../assets/js/customer_tracking.js') ?>"></script>
<script>
const BOOKING_ID   = <?= $bookingId ?>;
const BOOKING_LAT  = <?= $booking['lat'] === null ? 'null' : (float)$booking['lat'] ?>;
const BOOKING_LNG  = <?= $booking['lng'] === null ? 'null' : (float)$booking['lng'] ?>;
const POLL_INTERVAL = <?= LOCATION_POLL_INTERVAL ?> * 1000;

const map = L.map('trackMap', { zoomControl: false });
L.control.zoom({ position: 'topright' }).addTo(map);

// Define map layer variables globally
let currentTileLayer = null;

function updateMapTheme() {
    if (currentTileLayer) {
        map.removeLayer(currentTileLayer);
    }
    
    currentTileLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
      maxZoom: 19
    }).addTo(map);

    currentTileLayer.on('load', () => {
        document.getElementById('trackMap')?.classList.remove('skeleton');
    });
}

// Initial load
updateMapTheme();

// Listen for theme toggle clicks
document.addEventListener('DOMContentLoaded', () => {
    const themeBtn = document.getElementById('themeToggle');
    if (themeBtn) {
        themeBtn.addEventListener('click', () => {
            setTimeout(updateMapTheme, 50);
        });
    }
});

const hasServiceCoordinates = Number.isFinite(BOOKING_LAT) && Number.isFinite(BOOKING_LNG);
const mapCenter = hasServiceCoordinates ? [BOOKING_LAT, BOOKING_LNG] : [10.6765, 122.9509];
map.setView(mapCenter, 14);

// Customer pin
const customerIcon = L.divIcon({
  html: '<div style="background:#3B82F6;width:18px;height:18px;border-radius:50%;border:3px solid #fff;box-shadow:0 0 12px rgba(59,130,246,.6)"></div>',
  className: '', iconAnchor: [9, 9]
});
if (hasServiceCoordinates) {
  L.marker([BOOKING_LAT, BOOKING_LNG], { icon: customerIcon }).addTo(map)
    .bindPopup('<strong><?= addslashes(svgIcon("pin", 14)) ?> Service Address</strong>');
}

// Worker marker icons
function makeWorkerIcon(state) {
  const color = state === 'live' ? '#10B981' : '#F59E0B';
  const anim = state === 'live' ? 'pulse-glow' : 'pulse-glow-stale';
  return L.divIcon({
    html: '<div style="background:' + color + ';width:20px;height:20px;border-radius:50%;border:3px solid #fff;box-shadow:0 0 12px rgba(16,185,129,.6);animation:' + anim + ' 2s infinite;transition:background 0.3s"></div>',
    className: '', iconAnchor: [10, 10]
  });
}
let workerMarker = null;
let firstWorkerFit = false;

setTimeout(() => map.invalidateSize(), 0);
window.addEventListener('resize', () => { map.invalidateSize(); if (workerMarker) requestAnimationFrame(fitTrackingView); });

// ── Recenter ──
const recenterMap = () => {
  fitTrackingView();
};
function fitTrackingView() {
  if (!workerMarker) return;
  const wp = workerMarker.getLatLng();
  const area = document.getElementById('trackMap').getBoundingClientRect();
  const sheet = document.querySelector('.tracking-bottom-sheet')?.getBoundingClientRect();
  const bottom = Math.min(Math.max(0,area.height-160),Math.max(80,sheet ? area.bottom-sheet.top+24 : 80));
  if (hasServiceCoordinates) map.fitBounds([[BOOKING_LAT, BOOKING_LNG], [wp.lat, wp.lng]], { paddingTopLeft:[36,76],paddingBottomRight:[36,bottom],maxZoom:16,animate:false });
  else map.setView([wp.lat, wp.lng], 15);
}
document.getElementById('recenterMap').addEventListener('click', recenterMap);

// ── Utilities ──
function haversine(lat1, lng1, lat2, lng2) {
  const R = 6371, dLat = (lat2-lat1)*Math.PI/180, dLng = (lng2-lng1)*Math.PI/180;
  const a = Math.sin(dLat/2)**2 + Math.cos(lat1*Math.PI/180)*Math.cos(lat2*Math.PI/180)*Math.sin(dLng/2)**2;
  return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
}

function formatDistance(km) {
  if (km < 1) return Math.round(km * 1000) + ' m';
  return km.toFixed(1) + ' km';
}

// ── Smooth marker animation ──
let animFrame = null;
function smoothMoveMarker(marker, targetLat, targetLng, duration) {
  if (animFrame) cancelAnimationFrame(animFrame);
  const start = marker.getLatLng();
  const startTime = performance.now();
  duration = duration || 800;
  function step(now) {
    const t = Math.min((now - startTime) / duration, 1);
    const ease = t < 0.5 ? 2*t*t : -1+(4-2*t)*t; // easeInOutQuad
    const lat = start.lat + (targetLat - start.lat) * ease;
    const lng = start.lng + (targetLng - start.lng) * ease;
    marker.setLatLng([lat, lng]);
    if (t < 1) animFrame = requestAnimationFrame(step);
  }
  animFrame = requestAnimationFrame(step);
}

// ── Distance display ──
function updateDistance(wLat, wLng) {
  const distVal = document.getElementById('distanceValue');
  if (!distVal) return;
  if (!hasServiceCoordinates) {
    distVal.textContent = 'Destination coordinates unavailable';
    return;
  }
  const dist = haversine(wLat, wLng, BOOKING_LAT, BOOKING_LNG);
  distVal.textContent = formatDistance(dist) + ' straight-line';
}

// One controller drives the existing map; no map reinitialization during polling.
const workerDisplayName = <?= json_encode((string)$booking['worker_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function clearWorkerLocation() {
  if (animFrame) cancelAnimationFrame(animFrame);
  animFrame = null;
  if (workerMarker) map.removeLayer(workerMarker);
  workerMarker = null;
}
function setWorkerLocation(result) {
  if (!workerMarker) {
    workerMarker = L.marker([result.lat,result.lng], {icon:makeWorkerIcon('live')}).addTo(map);
    if (hasServiceCoordinates && !firstWorkerFit) {
      firstWorkerFit = true;
      requestAnimationFrame(fitTrackingView);
    }
  } else {
    const previous = workerMarker.getLatLng();
    if (previous.lat !== result.lat || previous.lng !== result.lng) smoothMoveMarker(workerMarker,result.lat,result.lng,800);
  }
  const popup = document.createElement('span');
  popup.textContent = workerDisplayName + ' · Authorized live location';
  workerMarker.bindPopup(popup);
  updateDistance(result.lat,result.lng);
}
function ageText(ms) {
  if (ms === null || !Number.isFinite(ms)) return '';
  const seconds = Math.max(0,Math.floor(ms/1000));
  return seconds < 5 ? 'just now' : seconds < 60 ? seconds+'s ago' : seconds < 3600 ? Math.floor(seconds/60)+'m ago' : Math.floor(seconds/3600)+'h ago';
}
function renderTrackingState(state,details) {
  const badge = document.getElementById('liveBadge');
  const badgeText = document.getElementById('liveBadgeText');
  const label = document.getElementById('trackingState');
  const freshness = document.getElementById('trackingFreshness');
  const connection = document.getElementById('trackingConnectionNote');
  const distance = document.getElementById('distanceValue');
  badge?.classList.remove('live','stale');
  if (state !== 'live') {
    clearWorkerLocation();
    if (distance) distance.textContent = state === 'ended' ? 'Tracking ended' : 'Distance unavailable until a valid GPS update';
  }
  if (state === 'live') {
    badge?.classList.add('live');
    if (badgeText) badgeText.textContent = 'LIVE · '+ageText(details.age_ms);
    if (label) label.textContent = 'On the way · tracking live';
  } else if (state === 'stale') {
    badge?.classList.add('stale');
    if (badgeText) badgeText.textContent = 'Location outdated';
    if (label) label.textContent = details.message || 'Location outdated. Waiting for a fresh update.';
  } else {
    if (badgeText) badgeText.textContent = state === 'ended' ? 'Tracking ended' : state === 'waiting' ? 'Waiting for location…' : 'Location unavailable';
    if (label) label.textContent = details.message || 'Waiting for first location…';
  }
  if (freshness) freshness.textContent = details.updated_at
    ? 'Last successful update '+ageText(details.age_ms)+(Number.isFinite(details.accuracy_m)?' · Accuracy ±'+Math.round(details.accuracy_m)+' m':'')
    : 'No fresh GPS update received yet.';
  if (connection) connection.textContent = details.statusError
    ? 'Booking status refresh is delayed; retrying safely.'
    : 'The worker must keep the booking page visible; background tabs or a locked screen may delay updates.';
}
window.FixItCustomerGPS = FixItCustomerTracking.start({
  bookingId: BOOKING_ID,
  travelSessionMs: <?= (int)$booking['travel_started_at_ms'] ?>,
  bookingStatus: <?= json_encode($booking['status']) ?>,
  requestState: <?= json_encode($arrivalRequestState) ?>,
  endpoint: <?= json_encode(BASE_URL . '/api/geofence.php') ?>,
  statusEndpoint: <?= json_encode(BASE_URL . '/api/booking_status.php') ?>,
  intervalMs: POLL_INTERVAL,
  maxAccuracy: <?= MAX_ARRIVAL_ACCURACY_METERS ?>,
  retryElement: document.getElementById('customerTrackingRetry'),
  onLocation: setWorkerLocation,
  onState: renderTrackingState,
  reload: () => location.reload()
});
window.addEventListener('pagehide',clearWorkerLocation,{once:true});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
