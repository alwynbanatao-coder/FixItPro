<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/TravelEligibility.php';
require_once __DIR__ . '/../includes/classes/ArrivalPolicy.php';
require_once __DIR__ . '/../includes/classes/ActiveJobPolicy.php';
requireLogin(ROLE_WORKER);
$user   = getCurrentUser();
$pdo    = getDB();
$wp     = getCurrentWorkerProfile();
require_once __DIR__ . '/../includes/worker_onboarding.php';
$onboarding = workerOnboardingSummary($pdo,$user,$wp);

require_once __DIR__ . '/../includes/worker_pending_requests.php';
$pendingBookings = getWorkerPendingRequests($pdo, (int)$user['id']);

// Appointments scheduled for today and later, kept separate for quick scanning.
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS customer_name, u.phone AS customer_phone
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('accepted','arrived','in_progress')
      AND b.scheduled_at >= CURDATE() AND b.scheduled_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
    ORDER BY b.scheduled_at ASC
");
$stmt->execute([$user['id']]);
$todayBookings = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS customer_name, u.phone AS customer_phone
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('accepted','arrived')
      AND b.scheduled_at >= DATE_ADD(CURDATE(), INTERVAL 1 DAY)
    ORDER BY b.scheduled_at ASC LIMIT 8
");
$stmt->execute([$user['id']]);
$upcomingBookings = $stmt->fetchAll();

// Explicit selection stays bound across reloads; otherwise prefer lifecycle occupancy.
$activeSessions = ActiveJobPolicy::sessions($pdo, (int)$user['id']);
$selectedBookingId = max(0, (int)($_GET['booking_id'] ?? 0));
$selectionClause = $selectedBookingId > 0 ? ' AND b.id=?' : '';
$activePredicate = ActiveJobPolicy::sql();
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS customer_name, u.phone AS customer_phone
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('accepted','arrived','in_progress')
      $selectionClause
    ORDER BY CASE WHEN b.status='in_progress' THEN 0 WHEN b.status='arrived' THEN 1 WHEN $activePredicate THEN 2 ELSE 3 END, b.scheduled_at ASC, b.id ASC
    LIMIT 1
");
$stmt->execute($selectedBookingId > 0 ? [$user['id'], $selectedBookingId] : [$user['id']]);
$activeJob = $stmt->fetch();
$arrivalRequest = null;
if ($activeJob) {
    $arrivalStmt = $pdo->prepare('SELECT id,status,resolution_reason FROM booking_arrival_requests WHERE booking_id=? ORDER BY id DESC LIMIT 1');
    $arrivalStmt->execute([(int)$activeJob['id']]);
    $arrivalRequest = $arrivalStmt->fetch() ?: null;
}
$arrivalRequestState = $arrivalRequest ? $arrivalRequest['id'] . ':' . $arrivalRequest['status'] : '';
$canStartWork = $activeJob && $activeJob['status'] === 'arrived' && count($activeSessions) === 1 && ArrivalPolicy::confirmed($pdo, $activeJob);
$travelEligibility = $activeJob ? ActiveJobPolicy::travelEligibility($pdo, $activeJob) : ['can_start'=>false,'reason'=>''];
if (!$user['is_verified'] || empty($user['email_verified_at'])) $travelEligibility = ['can_start'=>false,'reason'=>'Worker approval and email verification are required before travel.'];
$activeTravelBookingId = $activeJob && ActiveJobPolicy::canTrack($activeJob, $activeSessions)
    ? (int)$activeJob['id']
    : 0;

// Stats
$statsStmt = $pdo->prepare("SELECT COUNT(*) AS total,
    COALESCE(SUM(total_price), 0) AS completed_value,
    (SELECT COUNT(*) FROM bookings WHERE worker_id=? AND status='pending') AS pending_count
    FROM bookings WHERE worker_id=? AND status='completed'");
$statsStmt->execute([$user['id'], $user['id']]);
$stats = $statsStmt->fetch();
$reviewStmt = $pdo->prepare('SELECT COUNT(*) AS total, AVG(rating) AS average FROM reviews WHERE worker_id=? AND is_hidden=0');
$reviewStmt->execute([$user['id']]);
$ratingStats = $reviewStmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_availability') {
    verifyCsrf();
    $availableValue = (string)($_POST['available'] ?? '');
    if (!in_array($availableValue, ['0', '1'], true)) {
        http_response_code(400);
        exit('Invalid availability value.');
    }
    $newAvail = (int)$availableValue;
    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (isset($_POST['ajax']) && $_POST['ajax'] === '1');
    if ($newAvail === 1 && (empty($user['email_verified_at']) || !$user['is_verified'])) {
        $msg = 'Please verify your email and wait for admin approval before going online.';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $msg]);
            exit;
        }
        flash('error', $msg);
        redirect('/worker/dashboard.php');
    }
    $pdo->prepare('UPDATE worker_profiles SET is_available=? WHERE user_id=?')->execute([$newAvail, $user['id']]);
    $msg = $newAvail ? 'You are now Online — ready to receive bookings!' : 'You are now Offline.';
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'is_available' => $newAvail, 'message' => $msg]);
        exit;
    }
    flash('success', $msg);
    redirect('/worker/dashboard.php');
}

$pageTitle = 'Worker Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1>My Dashboard</h1>
    <p>Manage your jobs and availability.</p>
  </div>
  <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap">
    <span id="availStatusText" style="font-size:.875rem;color:var(--text-secondary);display:inline-flex;align-items:center;gap:6px;">
      <span class="status-dot" style="width:8px;height:8px;border-radius:50%;background:<?= $wp['is_available'] ? 'var(--color-secondary)' : 'var(--text-muted)' ?>;"></span>
      <span id="availLabel"><?= $wp['is_available'] ? 'Online & Available' : 'Offline' ?></span>
    </span>
    <form method="POST" action="<?= BASE_URL ?>/worker/dashboard.php" id="toggleAvailabilityForm" style="margin:0">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="toggle_availability">
      <input type="hidden" name="available" id="availInputVal" value="<?= $wp['is_available'] ? 0 : 1 ?>">
      <button type="submit" id="btnToggleAvail" class="btn btn-sm <?= $wp['is_available'] ? 'btn-danger' : 'btn-secondary' ?>">
        <?= $wp['is_available'] ? 'Go Offline' : 'Go Online' ?>
      </button>
    </form>
  </div>
</div>

<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>
<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger" role="alert"><?= e($errorFlash) ?></div><?php endif; ?>

<script>
window.FIXITPRO_CSRF_TOKEN = '<?= csrf() ?>';
window.FIXITPRO_BASE_URL = '<?= BASE_URL ?>';
window.FIXITPRO_SERVER_NOW_MS = <?= (int)floor(microtime(true) * 1000) ?>;
</script>

<!-- Native HTML5 Audio Chime with base64 2-tone bell chime -->
<audio id="dispatchChimeAudio" preload="auto">
  <source src="data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YVYGAACBhYqFb210eYmSkpucnp6fnqGjpKWmpqeqqqurq6ytrq2urq2tra6trq2tra2tra2traysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKys" type="audio/wav">
</audio>

<div id="dispatchStatus" class="alert alert-warning alert-persistent" role="status" hidden></div><!-- Incoming Job Modal: stored booking deadline -->
<div id="incomingJobModal" class="dispatch-modal-overlay" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="modalClientName">
  <div class="dispatch-modal-card">
    <div class="dispatch-modal-header" style="flex-wrap:wrap;gap:.5rem;">
      <span class="dispatch-badge">
        <span class="dispatch-pulse-dot"></span>
        Incoming Request
      </span>
      <button type="button" id="btnDispatchClose" class="btn btn-ghost btn-sm" style="color:#E2E8F0;" aria-label="Close request popup">Close</button><div class="dispatch-timer-box">
        <span class="dispatch-timer-val" id="modalTimerVal">—</span>
        <span class="dispatch-timer-lbl">Remaining</span>
      </div>
    </div>
    
    <div class="dispatch-modal-body">
      <div class="dispatch-service-row">
        <div class="dispatch-service-icon" id="modalServiceIcon">
          <?= svgIcon('wrench', 28) ?>
        </div>
        <div class="dispatch-service-info">
          <h3 id="modalServiceName">Plumbing Service</h3>
          <p>Requested by <strong id="modalClientName" style="color:#F8FAFC;">Client</strong></p>
        </div>
      </div>

      <div class="dispatch-details-grid">
        <div class="dispatch-detail-item">
          <span class="dispatch-detail-lbl">Service Time</span>
          <span class="dispatch-detail-val" id="modalScheduledTime">Immediate Request</span>
        </div>
        <div class="dispatch-detail-item">
          <span class="dispatch-detail-lbl">Estimated Fee</span>
          <span class="dispatch-detail-val dispatch-fee-highlight" id="modalEstimatedFee">₱350.00</span>
        </div>
        <div class="dispatch-detail-item full-width">
          <span class="dispatch-detail-lbl">Location (Street / Barangay)</span>
          <span class="dispatch-detail-val" id="modalAddress">
            <?= svgIcon('pin', 16) ?> <span id="modalAddressText">Bacolod City</span>
          </span>
        </div>
        <div class="dispatch-detail-item full-width" id="modalNotesRow" style="display:none;">
          <span class="dispatch-detail-lbl">Customer Notes</span>
          <span class="dispatch-detail-val" id="modalNotes" style="font-size:0.85rem;color:#94A3B8;font-weight:400;"></span>
        </div>
      </div>
    </div>

    <p id="dispatchModalStatus" role="status" style="padding:0 1.5rem;color:var(--text-secondary)"></p><div class="dispatch-modal-actions">
      <button type="button" id="btnDispatchAccept" class="btn-dispatch-accept">
        <?= svgIcon('checkmark', 18) ?> Accept Job
      </button>
      <button type="button" id="btnDispatchDecline" class="btn-dispatch-decline">
        Decline
      </button>
    </div>
  </div>
</div>

<section class="card mb-3" id="workerOnboarding" aria-labelledby="onboardingTitle">
  <h3 id="onboardingTitle"><?= $onboarding['ready'] ? 'Your setup is ready for booking requests' : 'Finish setting up your worker account' ?></h3>
  <p style="color:var(--text-secondary);font-size:.875rem">Review your setup below. Each appointment depends on your available schedule and services.</p>
  <ul style="list-style:none;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:.75rem">
  <?php foreach ($onboarding['items'] as $item): ?>
    <li style="padding:.75rem;border:1px solid var(--border);border-radius:var(--radius-md);min-width:0">
      <strong><?= $item['done'] ? '✓' : '○' ?> <?= e($item['label']) ?></strong>
      <small style="display:block;color:var(--text-secondary);margin:.3rem 0"><?= e($item['detail']) ?></small>
      <?php if (!$item['done'] || $item['label'] !== 'Email verified'): ?><a href="<?= e(BASE_URL.$item['url']) ?>"><?= $item['done'] ? 'Review' : 'Continue' ?></a><?php endif; ?>
    </li>
  <?php endforeach; ?>
  </ul>
  <p style="font-size:.875rem;margin:.5rem 0"><?= e($onboarding['availability']) ?></p>
  <?php if ($onboarding['pending_certifications']): ?><p style="font-size:.875rem">Certification submissions awaiting review: <?= (int)$onboarding['pending_certifications'] ?>. <a href="<?= BASE_URL ?>/worker/verification.php">View submissions</a></p><?php endif; ?>
  <?php if (empty($wp['service_lat']) || empty($wp['service_lng'])): ?><p style="font-size:.875rem;margin-bottom:0">Recommended: <a href="<?= BASE_URL ?>/worker/profile.php#location-section">set your service base pin</a> to help customers find you. This does not start live location sharing.</p><?php endif; ?>
</section>

<?php if ($selectedBookingId > 0 && !$activeJob): ?>
<p class="alert alert-info alert-persistent" role="status">This selected booking has ended or is unavailable. Location sharing from this page is stopped. <a href="<?= BASE_URL ?>/worker/dashboard.php">Open the current job dashboard</a>.</p>
<?php elseif (count($activeSessions) > 1): ?>
<p class="alert alert-warning alert-persistent" role="status">Conflicting active jobs need review. Location sharing is paused; contact support before starting another job.</p>
<?php endif; ?>
<!-- Active Job Handoff Section (Simplified View) -->
<div id="activeJobHandoffSection" class="active-job-handoff-card" style="<?= $activeJob ? 'display:block;' : 'display:none;' ?>">
  <div class="active-job-header">
    <div>
      <div class="active-job-status-pill">
        <?= svgIcon('wrench', 16) ?> <span id="activeJobStatusText"><?= $activeJob ? e(ucwords(str_replace('_', ' ', $activeJob['status']))) : 'Active Job' ?></span>
      </div>
      <h2 style="margin:0.5rem 0 0.2rem;font-size:1.35rem;font-weight:700;color:var(--text-primary);">
        <span id="activeJobServiceName"><?= $activeJob ? e($activeJob['cat_name']) : 'Service' ?></span> · <span id="activeJobCustomerName"><?= $activeJob ? e($activeJob['customer_name']) : 'Customer' ?></span>
      </h2>
      <?php if ($activeJob): ?><small id="selectedJobIdentity">Booking #<?= (int)$activeJob['id'] ?> · <?= $activeSessions && (int)$activeSessions[0]['id'] === (int)$activeJob['id'] ? 'Active job' : 'Selected appointment' ?></small><?php endif; ?>
      <div style="font-size:0.88rem;color:var(--text-secondary);display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:0.35rem;">
        <span id="activeJobScheduledAt"><?= $activeJob ? date('D, M j · g:i A', strtotime($activeJob['scheduled_at'])) : '' ?></span>
        <span id="activeJobEstimate"><?php if ($activeJob && $activeJob['estimated_duration_hours'] !== null): ?>Estimated work: <?= (int)$activeJob['estimated_duration_hours'] ?> hours · Est. ₱<?= number_format((float)$activeJob['estimated_labor_cost'], 2) ?><?php endif; ?></span>
        <a href="<?= $activeJob && !empty($activeJob['customer_phone']) ? 'tel:' . e((string)$activeJob['customer_phone']) : '#' ?>" id="activeJobPhoneLink" style="<?= $activeJob && !empty($activeJob['customer_phone']) ? '' : 'display:none;' ?>;color:var(--color-primary);font-weight:600;text-decoration:none;">
          <?= svgIcon('phone', 14) ?> <span id="activeJobPhoneText">Call <?= $activeJob && !empty($activeJob['customer_phone']) ? e((string)$activeJob['customer_phone']) : '' ?></span>
        </a>
      </div>
    </div>
  </div>

  <!-- Location Handoff with Google Maps Native Directions Intent -->
  <?php
    $initialDest = $activeJob ? (
      isset($activeJob['lat'], $activeJob['lng']) && $activeJob['lat'] !== null && $activeJob['lng'] !== null
        ? ((float)$activeJob['lat'] . ',' . (float)$activeJob['lng'])
        : ($activeJob['address'] . ', Bacolod City')
    ) : 'Bacolod City';
    $initialDirectionsUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($initialDest);
  ?>
  <div class="active-job-location-box">
    <div style="display:flex;align-items:flex-start;gap:0.75rem;">
      <div style="color:var(--color-primary);margin-top:2px;"><?= svgIcon('pin', 22) ?></div>
      <div>
        <div style="font-size:0.75rem;text-transform:uppercase;font-weight:700;color:var(--text-muted);letter-spacing:0.04em;">Service Destination Address</div>
        <div id="activeJobAddress" style="font-size:1rem;font-weight:600;color:var(--text-primary);margin-top:2px;">
          <?= $activeJob ? e($activeJob['address']) : 'Bacolod City' ?>
        </div>
      </div>
    </div>
    <a href="<?= e($initialDirectionsUrl) ?>" id="btnActiveJobDirections" target="_blank" rel="noopener noreferrer" class="btn-directions">
      <?= svgIcon('map', 18) ?> Get Directions ↗
    </a>
  </div>

  <div style="margin:.75rem 0">
    <p id="workerGpsStatus" role="status" style="color:var(--text-secondary);font-size:.875rem"></p>
    <button id="workerGpsRetry" type="button" class="btn btn-secondary btn-sm" hidden>Retry location access</button>
    <?php if ($activeTravelBookingId): ?><small style="display:block;color:var(--text-secondary)">Keep this booking page open and visible during travel. Background tabs or a locked screen may delay GPS updates.</small><?php endif; ?>
  </div>
  <!-- Quick Action Buttons -->
  <div class="active-job-quick-actions">
    <a href="<?= BASE_URL ?>/chat.php<?= $activeJob ? '?booking_id=' . (int)$activeJob['id'] : '' ?>" id="btnActiveJobChat" class="btn btn-secondary btn-sm">
      <?= svgIcon('message', 16) ?> Start Chat
    </a>
    
    <?php if ($activeJob): ?>
      <?php if ($activeJob['status'] === 'accepted' && empty($activeJob['travel_started_at'])): ?>
      <form id="travelStartForm" method="POST" action="<?= BASE_URL ?>/api/booking.php" data-travel-eligible="<?= $travelEligibility['can_start'] ? '1' : '0' ?>" style="display:inline;flex:1 1 auto;">
        <input type="hidden" name="action" value="start_travel"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button id="btnStartTravel" type="submit" class="btn btn-primary btn-sm" style="width:100%" <?= !$travelEligibility['can_start'] ? 'disabled' : '' ?> aria-describedby="travelEligibilityMessage">
          <?= svgIcon('map', 16) ?> Continue Travel
        </button>
        <small id="travelEligibilityMessage" role="status" style="display:block;margin-top:.5rem;color:var(--text-secondary)"><?= e($travelEligibility['reason']) ?></small>
      </form>
      <?php elseif ($activeJob['status'] === 'accepted' && !empty($activeJob['travel_started_at'])): ?>
      <div style="flex:1 1 100%;min-width:0">
      <form id="arrivalGpsForm" method="POST" action="<?= BASE_URL ?>/api/booking.php" data-travel-session="<?= (int)$activeJob['travel_started_at_ms'] ?>" style="display:block">
        <input type="hidden" name="action" value="mark_arrived"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary btn-sm" style="width:100%" <?= !$activeTravelBookingId ? 'disabled' : '' ?>>
          <?= svgIcon('checkmark', 16) ?> I've Arrived
        </button>
      </form>
      <p id="arrivalFeedback" role="status" style="color:var(--text-secondary);font-size:.875rem;margin:.5rem 0">GPS will verify arrival at the confirmed destination. If unavailable, request manual confirmation below.</p>
      <?php if (($arrivalRequest['status'] ?? '') === 'pending'): ?>
        <p id="arrivalPending" role="status">Pending Confirmation — waiting for the customer or administrator. Start Work remains unavailable.</p>
      <?php elseif (empty($activeJob['proposed_time'])): ?>
        <?php if (($arrivalRequest['status'] ?? '') === 'rejected'): ?><p role="status">Arrival was not confirmed. Retry GPS or submit a new request. <?= e($arrivalRequest['resolution_reason'] ?? '') ?></p><?php endif; ?>
        <details id="manualArrivalDetails"><summary>Request Manual Confirmation</summary>
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:grid;gap:.5rem;margin-top:.5rem">
          <input type="hidden" name="action" value="request_manual_arrival"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <label>Why confirmation is needed<textarea class="form-control" name="reason" required minlength="10" maxlength="2000" rows="2"></textarea></label>
          <label>GPS or destination problem<textarea class="form-control" name="gps_failure_details" required minlength="5" maxlength="2000" rows="2"></textarea></label>
          <button class="btn btn-secondary btn-sm" type="submit" data-confirm="Request independent arrival confirmation? This does not start work.">Send confirmation request</button>
        </form></details>
      <?php else: ?><p>Resolve the rescheduling proposal before confirming arrival.</p><?php endif; ?>
      </div>
      <?php elseif ($activeJob['status'] === 'arrived'): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;flex:1 1 auto;">
        <input type="hidden" name="action" value="start"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary btn-sm" style="width:100%" data-confirm="Start service now?" <?= !$canStartWork ? 'disabled' : '' ?>>
          <?= svgIcon('wrench', 16) ?> Start Work
        </button>
        <small role="status"><?= $canStartWork ? 'Arrival confirmed by ' . (($activeJob['arrival_method'] ?? '') === 'gps' ? 'GPS.' : 'customer or administrator.') : 'Arrival evidence is missing. Contact support before starting work.' ?></small>
      </form>
      <?php elseif ($activeJob['status'] === 'in_progress'): ?>
      <div id="completionArea" style="width:100%">
        <button type="button" id="photoUploadBox" aria-controls="proofInput" onclick="document.getElementById('proofInput').click()" style="display:block;width:100%;font:inherit;color:inherit;cursor:pointer;border:2px dashed var(--border);border-radius:var(--radius-md);padding:1.5rem;text-align:center;transition:all .2s;background:var(--bg-secondary)">
          <div style="font-size:.875rem;font-weight:600;color:var(--text-primary);margin-bottom:.25rem">Upload Photo of Finished Work</div>
          <div style="font-size:.75rem;color:var(--text-muted)">Tap to select photo proof before completing</div>
        </button>
        <div id="photoPreview" style="display:none;margin-top:.75rem">
          <div style="position:relative;border-radius:var(--radius-md);overflow:hidden;border:1px solid var(--border)">
            <img id="photoPreviewImg" src="" style="width:100%;height:180px;object-fit:cover;" alt="Proof Preview">
            <button type="button" onclick="removePhoto()" style="position:absolute;top:.5rem;right:.5rem;background:rgba(0,0,0,.6);border:none;border-radius:50%;width:28px;height:28px;color:#fff;">✕</button>
          </div>
          <p id="photoFileName" style="font-size:.8rem;overflow-wrap:anywhere;margin-top:.5rem"></p>
        </div>
        <input type="file" id="proofInput" name="proof_image" accept="image/*" style="display:none" form="completeForm" onchange="handlePhotoSelection(this)">
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" id="completeForm" style="display:none;margin-top:.75rem" enctype="multipart/form-data">
          <input type="hidden" name="action" value="complete"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <button type="submit" class="btn btn-secondary btn-sm" style="width:100%" data-confirm="Complete this job and finalize its recorded labor billing?"><?= svgIcon('checkmark', 16) ?> Complete Job</button>
        </form>
      </div>
      <?php endif; ?>

      <?php if ($activeJob['status'] === 'accepted'): ?>
      <button type="button" onclick="cancelAcceptedBooking(<?= (int)$activeJob['id'] ?>, '<?= csrf() ?>')" class="btn btn-danger btn-sm">
        <?= svgIcon('x-mark', 14) ?> Cancel Booking
      </button>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<!-- Idle Dashboard Widgets (hidden while an active job is underway) -->
<div id="idleDashboardWidgets" class="<?= $activeJob ? 'is-hidden' : '' ?>">

<!-- KPI Cards -->
<div class="kpi-grid">
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Jobs Completed</span>
      <span class="kpi-value"><?= (int)$stats['total'] ?></span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('checkmark', 28, 'icon-md') ?></div>
  </div>
  <div class="kpi-card">
    <div class="kpi-info">
      <span class="kpi-label">Average Rating</span>
      <span class="kpi-value" style="display:inline-flex;align-items:center;gap:4px;">
        <?= ((int)$ratingStats['total'] > 0) ? number_format((float)$ratingStats['average'], 1) . ' ' . svgIcon('star', 18) : 'New Pro' ?>
      </span>
    </div>
    <div class="kpi-icon purple"><?= svgIcon('star', 28, 'icon-md') ?></div>
  </div>
</div>

<div style="display:flex;gap:.75rem;flex-wrap:wrap;margin:.25rem 0 1rem">
  <a href="<?= BASE_URL ?>/worker/profile.php" class="btn btn-ghost btn-sm">Manage profile, services &amp; prices</a>
  <a href="<?= BASE_URL ?>/worker/verification.php" class="btn btn-ghost btn-sm">Verification</a>
  <a href="<?= BASE_URL ?>/worker/calendar.php" class="btn btn-ghost btn-sm">Schedule &amp; availability</a>
</div>

<div id="pendingRequestNotice" class="alert alert-warning alert-persistent" role="status" <?= !$pendingBookings ? 'hidden' : '' ?>>
  <span id="pendingRequestNoticeCount"><?= count($pendingBookings) ?></span> booking requests waiting for your response.
  <a href="#incoming-requests" style="font-weight:700;text-decoration:underline">Review requests</a>
</div>

</div><!-- /#idleDashboardWidgets; appointments remain available during an active job -->
<section class="card mb-3" aria-labelledby="today-title">
  <div class="flex-between mb-2">
    <h3 id="today-title">Today's Appointments <span class="badge badge-neutral"><?= count($todayBookings) ?></span></h3>
  </div>
  <?php if (!$todayBookings): ?>
  <p style="margin:0;color:var(--text-muted)">No confirmed appointments scheduled for today.</p>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:.75rem">
    <?php foreach ($todayBookings as $appointment): ?>
    <?php
      $appointmentDestination = isset($appointment['lat'], $appointment['lng'])
        && $appointment['lat'] !== null && $appointment['lng'] !== null
          ? (float)$appointment['lat'] . ',' . (float)$appointment['lng']
          : $appointment['address'] . ', Bacolod City';
      $appointmentMapUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($appointmentDestination);
    ?>
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;padding:.75rem 0;border-top:1px solid var(--border)">
      <div>
        <strong><?= date('g:i A', strtotime($appointment['scheduled_at'])) ?> · <?= e($appointment['cat_name']) ?></strong>
        <div style="font-size:.875rem;color:var(--text-secondary)"><?= e($appointment['customer_name']) ?> · <?= e($appointment['address']) ?></div>
        <?php if (!empty($appointment['customer_phone'])): ?><a href="tel:<?= e($appointment['customer_phone']) ?>" style="font-size:.875rem">Call <?= e($appointment['customer_phone']) ?></a><?php endif; ?>
      </div>
      <div style="display:flex;align-items:center;gap:.75rem;flex-wrap:wrap;max-width:100%">
        <span data-status="<?= e($appointment['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $appointment['status']))) ?></span>
        <a href="<?= e($appointmentMapUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-ghost btn-sm">Open route ↗</a>
        <a href="<?= BASE_URL ?>/worker/dashboard.php?booking_id=<?= (int)$appointment['id'] ?>#activeJobHandoffSection" class="btn btn-ghost btn-sm">Manage job</a>
        <button type="button" onclick="fileComplaint(<?= (int)$appointment['id'] ?>, '<?= e(addslashes($appointment['cat_name'])) ?>')" class="btn btn-ghost btn-sm" style="color:var(--color-danger);border:1px solid var(--border);" title="Report Dispute / Customer Issue">
          <?= svgIcon('alert', 12) ?> Dispute
        </button>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>



<section class="card mb-3" aria-labelledby="upcoming-title">
  <div class="flex-between mb-2">
    <h3 id="upcoming-title">Upcoming Jobs <span class="badge badge-neutral"><?= count($upcomingBookings) ?></span></h3>
    <a href="<?= BASE_URL ?>/worker/calendar.php" class="btn btn-ghost btn-sm">Open schedule</a>
  </div>
  <?php if (!$upcomingBookings): ?>
  <p style="margin:0;color:var(--text-muted)">No confirmed future jobs yet.</p>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:.65rem">
    <?php foreach ($upcomingBookings as $job): ?>
    <div id="booking-<?= (int)$job['id'] ?>" style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;padding:.65rem 0;border-top:1px solid var(--border)">
      <div>
        <strong><?= date('D, M j · g:i A', strtotime($job['scheduled_at'])) ?> · <?= e($job['cat_name']) ?></strong>
        <div style="font-size:.875rem;color:var(--text-secondary)"><?= e($job['customer_name']) ?> · <?= e($job['address']) ?></div>
      </div>
      <div style="display:flex;align-items:center;gap:.75rem;flex-wrap:wrap;max-width:100%">
        <span data-status="<?= e($job['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $job['status']))) ?></span>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= (int)$job['id'] ?>" class="btn btn-ghost btn-sm">Message</a>
        <a href="<?= BASE_URL ?>/worker/dashboard.php?booking_id=<?= (int)$job['id'] ?>#activeJobHandoffSection" class="btn btn-ghost btn-sm">Manage job</a>
        <button type="button" onclick="fileComplaint(<?= (int)$job['id'] ?>, '<?= e(addslashes($job['cat_name'])) ?>')" class="btn btn-ghost btn-sm" style="color:var(--color-danger);border:1px solid var(--border);" title="Report Dispute / Customer Issue">
          <?= svgIcon('alert', 12) ?> Dispute
        </button>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>


<div id="workerRequestList"><?= renderWorkerRequestList($pendingBookings) ?></div>

<script src="<?= BASE_URL ?>/assets/js/worker_location.js?v=<?= filemtime(__DIR__ . '/../assets/js/worker_location.js') ?>"></script>
<script>
// Immutable page identity: reloading an ended booking never silently selects another job.
const selectedJobId = <?= $activeJob ? (int)$activeJob['id'] : 0 ?>;
if (selectedJobId > 0) {
  const boundUrl = new URL(window.location.href);
  boundUrl.searchParams.set('booking_id', String(selectedJobId));
  history.replaceState(null, '', boundUrl);
}
window.FixItWorkerGPS = FixItWorkerLocation.start({
  workerId: <?= (int)$user['id'] ?>,
  bookingId: <?= $activeTravelBookingId ?>,
  travelSessionMs: <?= $activeTravelBookingId ? (int)$activeJob['travel_started_at_ms'] : 0 ?>,
  enabled: <?= json_encode($activeTravelBookingId > 0) ?>,
  disabledMessage: <?= json_encode($activeJob && in_array($activeJob['status'], ['arrived','in_progress'], true) ? 'Travel location sharing has ended after arrival confirmation.' : 'Location sharing starts only after authorized travel.') ?>,
  intervalMs: <?= LOCATION_POLL_INTERVAL * 1000 ?>,
  endpoint: <?= json_encode(BASE_URL . '/api/geofence.php') ?>,
  csrf: <?= json_encode(csrf()) ?>,
  maxAccuracy: <?= MAX_ARRIVAL_ACCURACY_METERS ?>,
  maxAgeMs: 60000,
  retryElement: document.getElementById('workerGpsRetry'),
  statusElement: document.getElementById('workerGpsStatus')
});
const activeJobId = <?= $activeJob ? (int)$activeJob['id'] : 0 ?>;
if (activeJobId > 0) {
  let bookingStatusFailures = 0;
  let bookingStatusTimer = null;
  let bookingStatusController = null, bookingStatusInFlight = false, bookingStatusStopped = false, bookingStatusGeneration = 0;
  const bookingRefreshStatus = document.getElementById('bookingRefreshStatus');
  async function refreshActiveBookingStatus() {
    if (bookingStatusStopped || bookingStatusInFlight || document.hidden || navigator.onLine === false) return;
    clearTimeout(bookingStatusTimer);
    bookingStatusInFlight = true;
    const generation = bookingStatusGeneration;
    const request = new AbortController(); bookingStatusController = request;
    const timeout = setTimeout(() => request.abort(), 12000);
    try {
      const response = await fetch('<?= BASE_URL ?>/api/booking_status.php?id=' + activeJobId, { cache: 'no-store', signal:request.signal });
      if (response.status === 401 || response.status === 403) {
        bookingStatusStopped = true;
        window.FixItWorkerGPS?.stop('Booking authorization ended. Refresh this selected booking and sign in if needed.');
        return;
      }
      const result = await response.json();
      if (bookingStatusStopped || generation !== bookingStatusGeneration) return;
      if (!response.ok || !result.success) throw new Error(result.error || 'Booking status refresh failed.');
      bookingStatusFailures = 0;
      if (<?= $activeTravelBookingId ?> > 0 && (!result.tracking_eligible || result.travel_started_at_ms !== <?= $activeTravelBookingId ? (int)$activeJob['travel_started_at_ms'] : 0 ?>)) {
        window.FixItWorkerGPS?.stop('This travel session ended. Open another booking explicitly to start its location sharing.');
      }
      if (result.arrival_request_state !== <?= json_encode($arrivalRequestState) ?>) { window.location.reload(); return; }
      if (typeof result.travel_can_start === 'boolean' && result.travel_can_start !== <?= json_encode($travelEligibility['can_start']) ?>) {
        window.location.reload(); return;
      }
      if (result.status && result.status !== <?= json_encode($activeJob['status'] ?? '') ?>) {
        window.location.reload();
        return;
      }
      if (bookingRefreshStatus) bookingRefreshStatus.textContent = '';
    } catch (error) {
      if (bookingStatusStopped || generation !== bookingStatusGeneration) return;
      bookingStatusFailures = Math.min(bookingStatusFailures + 1, 6);
      if (bookingRefreshStatus) {
        bookingRefreshStatus.textContent = 'Could not refresh booking status; retrying automatically. Updates may be delayed.';
      }
    } finally {
      clearTimeout(timeout); bookingStatusInFlight = false; bookingStatusController = null;
      if (!bookingStatusStopped && generation === bookingStatusGeneration && !document.hidden && navigator.onLine !== false) {
        bookingStatusTimer = setTimeout(refreshActiveBookingStatus, Math.min(30000 * (2 ** bookingStatusFailures), 60000));
      }
    }
  }
  bookingStatusTimer = setTimeout(refreshActiveBookingStatus, 30000);
  window.addEventListener('pagehide', () => {
    bookingStatusStopped = true; bookingStatusGeneration++; bookingStatusController?.abort();
    if (bookingStatusTimer !== null) clearTimeout(bookingStatusTimer);
  }, { once: true });
  function resumeBookingStatus() {
    if (bookingStatusStopped) return;
    bookingStatusGeneration++; clearTimeout(bookingStatusTimer); bookingStatusController?.abort();
    bookingStatusFailures = 0;
    if (!document.hidden && navigator.onLine !== false) bookingStatusTimer = setTimeout(refreshActiveBookingStatus, 0);
  }
  document.addEventListener('visibilitychange', resumeBookingStatus);
  window.addEventListener('online', resumeBookingStatus);
  window.addEventListener('offline', resumeBookingStatus);
}

// Reschedule Booking
async function rescheduleBooking(id, csrf) {
    const minDate = '<?= date('Y-m-d') ?>';
    const maxDate = '<?= date('Y-m-d', strtotime('+30 days')) ?>';
    const { value: datetime } = await SwalDark.fire({
        title: 'Propose Reschedule',
        html: `
            <div style="margin-bottom:12px;text-align:left;font-size:0.875rem;color:var(--text-secondary);">
                Select a standard start time to propose to the customer. The booking's original selected work duration will be preserved:
            </div>
            <div style="display:flex;flex-direction:column;gap:10px;text-align:left;">
                <div>
                    <label style="font-size:0.75rem;font-weight:600;text-transform:uppercase;color:var(--text-muted);display:block;margin-bottom:4px;">Date</label>
                    <input type="date" id="resched-date" class="form-control" min="${minDate}" max="${maxDate}" value="${minDate}">
                </div>
                <div>
                    <label style="font-size:0.75rem;font-weight:600;text-transform:uppercase;color:var(--text-muted);display:block;margin-bottom:4px;">Standard Start Time</label>
                    <select id="resched-slot" class="form-control">
                        <option value="08:00">08:00 AM</option>
                        <option value="10:00">10:00 AM</option>
                        <option value="13:00">01:00 PM</option>
                        <option value="15:00">03:00 PM</option>
                        <option value="17:00">05:00 PM</option>
                    </select>
                </div>
            </div>
        `,
        focusConfirm: false,
        showCancelButton: true,
        confirmButtonText: 'Propose New Time',
        confirmButtonColor: '#F59E0B',
        preConfirm: () => {
            const date = document.getElementById('resched-date').value;
            const slot = document.getElementById('resched-slot').value;
            if (!date || !slot) {
                Swal.showValidationMessage('Please select both a date and a time slot');
                return false;
            }
            return date + ' ' + slot + ':00';
        }
    });

    if (datetime) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        form.innerHTML = `<input type="hidden" name="action" value="reschedule"><input type="hidden" name="id" value="${id}"><input type="hidden" name="csrf_token" value="${csrf}"><input type="hidden" name="time" value="${datetime}">`;
        document.body.appendChild(form);
        form.submit();
    }
}

// Accept Booking
async function acceptBooking(id, csrf) {
    const result = await SwalDark.fire({
        title: 'Accept Booking?',
        text: 'Are you sure you want to commit to this scheduled service time?',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: 'Yes, Accept',
        confirmButtonColor: '#10B981'
    });

    if (result.isConfirmed) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        form.innerHTML = `<input type="hidden" name="action" value="accept"><input type="hidden" name="id" value="${id}"><input type="hidden" name="csrf_token" value="${csrf}">`;
        document.body.appendChild(form);
        form.submit();
    }
}

// Decline Booking
async function declineBooking(id, csrf, customerName) {
    const { value: reason } = await SwalDark.fire({
        title: 'Decline Booking',
        html: `Please provide a reason for declining <b>${customerName}</b>'s request. This will be sent to the customer.`,
        input: 'textarea',
        inputPlaceholder: 'e.g. Schedule conflict, out of coverage area...',
        inputAttributes: {
            'aria-label': 'Reason for declining'
        },
        showCancelButton: true,
        confirmButtonText: 'Decline Job',
        confirmButtonColor: '#EF4444',
        preConfirm: (text) => {
            if (!text || !text.trim()) {
                Swal.showValidationMessage('A reason is required to decline a booking');
            }
            return text ? text.trim() : '';
        }
    });

    if (reason) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        form.innerHTML = `<input type="hidden" name="action" value="decline"><input type="hidden" name="id" value="${id}"><input type="hidden" name="csrf_token" value="${csrf}"><input type="hidden" name="reason" value="${reason.replace(/"/g, '&quot;')}">`;
        document.body.appendChild(form);
        form.submit();
    }
}

async function cancelAcceptedBooking(id, csrf) {
    const result = await SwalDark.fire({
        title: 'Cancel accepted booking?',
        text: 'The customer will be notified and prompted to rebook. This cannot be undone.',
        input: 'textarea',
        inputLabel: 'Reason for cancellation',
        inputPlaceholder: 'Explain why you need to cancel this booking',
        inputAttributes: { 'aria-label': 'Reason for cancellation' },
        showCancelButton: true,
        confirmButtonText: 'Cancel Booking',
        confirmButtonColor: '#EF4444',
        preConfirm: (value) => {
            if (!value || !value.trim()) {
                Swal.showValidationMessage('A reason is required to cancel this booking');
                return false;
            }
            return value.trim();
        }
    });

    if (result.isConfirmed && result.value) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '<?= BASE_URL ?>/api/booking.php';
        for (const [name, value] of Object.entries({
            action: 'cancel',
            id: String(id),
            csrf_token: csrf,
            reason: result.value
        })) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    }
}

// Photo upload handling (real)
function handlePhotoSelection(input) {
  if (input.files && input.files[0]) {
    const reader = new FileReader();
    reader.onload = function(e) {
      document.getElementById('photoPreviewImg').src = e.target.result;
      document.getElementById('photoFileName').textContent = input.files[0].name;
      document.getElementById('photoUploadBox').style.display = 'none';
      document.getElementById('photoPreview').style.display = 'block';
      document.getElementById('completeForm').style.display = 'block';
    }
    reader.readAsDataURL(input.files[0]);
  }
}

function removePhoto() {
  document.getElementById('proofInput').value = '';
  document.getElementById('photoPreviewImg').src = '';
  document.getElementById('photoUploadBox').style.display = 'block';
  document.getElementById('photoPreview').style.display = 'none';
  document.getElementById('completeForm').style.display = 'none';
}

// (Live notifications are now handled globally in includes/header.php)

document.getElementById('toggleAvailabilityForm')?.addEventListener('submit', async function(e) {
  e.preventDefault();
  const form = this;
  const btn = document.getElementById('btnToggleAvail');
  const inputVal = document.getElementById('availInputVal');
  const label = document.getElementById('availLabel');
  const dot = form.closest('div')?.querySelector('.status-dot');
  
  if (btn) {
    btn.disabled = true;
    btn.textContent = 'Updating...';
  }

  const formData = new FormData(form);
  formData.append('ajax', '1');

  try {
    const res = await fetch(form.action, {
      method: 'POST',
      body: formData,
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    });
    const data = await res.json();
    if (data.success) {
      const isOnline = Boolean(data.is_available);
      inputVal.value = isOnline ? '0' : '1';
      btn.textContent = isOnline ? 'Go Offline' : 'Go Online';
      btn.className = 'btn btn-sm ' + (isOnline ? 'btn-danger' : 'btn-secondary');
      if (label) label.textContent = isOnline ? 'Online & Available' : 'Offline';
      if (dot) dot.style.background = isOnline ? 'var(--color-secondary)' : 'var(--text-muted)';
      SwalToast.fire({ icon: 'success', title: data.message });
    } else {
      SwalToast.fire({ icon: 'error', title: data.message || 'Could not update availability' });
      btn.textContent = inputVal.value === '0' ? 'Go Offline' : 'Go Online';
    }
  } catch (err) {
    form.submit();
  } finally {
    if (btn) btn.disabled = false;
  }
});
</script>
<script src="<?= BASE_URL ?>/assets/js/worker_dashboard.js?v=<?= filemtime(__DIR__ . '/../assets/js/worker_dashboard.js') ?>"></script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
