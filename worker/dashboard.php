<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);
$user   = getCurrentUser();
$pdo    = getDB();
$wp     = getCurrentWorkerProfile();

// Incoming booking requests
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS customer_name, u.phone AS customer_phone,
           u.address AS customer_address
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status = 'pending'
    ORDER BY b.scheduled_at ASC, b.created_at ASC
");
$stmt->execute([$user['id']]);
$pendingBookings = $stmt->fetchAll();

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

// Active job
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS customer_name, u.phone AS customer_phone
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('accepted','arrived','in_progress')
    LIMIT 1
");
$stmt->execute([$user['id']]);
$activeJob = $stmt->fetch();
$activeTravelBookingId = $activeJob && $activeJob['status'] === 'accepted' && !empty($activeJob['travel_started_at'])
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
</script>

<!-- Native HTML5 Audio Chime with base64 2-tone bell chime -->
<audio id="dispatchChimeAudio" preload="auto">
  <source src="data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YVYGAACBhYqFb210eYmSkpucnp6fnqGjpKWmpqeqqqurq6ytrq2urq2tra6trq2tra2tra2traysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKysrKys" type="audio/wav">
</audio>

<!-- Incoming Job Modal (5-Minute Window) -->
<div id="incomingJobModal" class="dispatch-modal-overlay" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="modalClientName">
  <div class="dispatch-modal-card">
    <div class="dispatch-modal-header">
      <span class="dispatch-badge">
        <span class="dispatch-pulse-dot"></span>
        Incoming Request
      </span>
      <div class="dispatch-timer-box">
        <span class="dispatch-timer-val" id="modalTimerVal">05:00</span>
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

    <div class="dispatch-modal-actions">
      <button type="button" id="btnDispatchAccept" class="btn-dispatch-accept">
        <?= svgIcon('checkmark', 18) ?> Accept Job
      </button>
      <button type="button" id="btnDispatchDecline" class="btn-dispatch-decline">
        Decline
      </button>
    </div>
  </div>
</div>

<?php if (!$user['is_verified']): ?>
<div class="card mb-3 bg-warning-subtle">
  <div style="display:flex;align-items:center;gap:1rem">
    <div style="color:var(--color-warning)"><?= svgIcon('hourglass', 32, 'icon-lg') ?></div>
    <div>
      <h4 style="color:var(--color-warning);margin-bottom:.25rem">Account Pending Verification</h4>
      <p style="font-size:.875rem;margin:0">Complete your profile and submit verification documents while your account is reviewed. <a href="<?= BASE_URL ?>/worker/verification.php">Open verification</a></p>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (empty($wp['service_lat']) || empty($wp['service_lng'])): ?>
<div class="card mb-3" style="border-left:4px solid var(--color-primary);background:rgba(99,102,241,0.06);">
  <div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;">
    <div style="display:flex;align-items:center;gap:0.85rem;">
      <div style="color:var(--color-primary);display:flex;align-items:center;"><?= svgIcon('pin', 26) ?></div>
      <div>
        <h4 style="margin:0 0 0.2rem;color:var(--text-primary);font-size:0.98rem;font-weight:700;">Set Your Service Base Location</h4>
        <p style="font-size:0.84rem;margin:0;color:var(--text-secondary);line-height:1.4;">
          You haven't set your home or shop location pin yet. Pinned workers remain discoverable to Bacolod customers even while offline.
        </p>
      </div>
    </div>
    <a href="<?= BASE_URL ?>/worker/profile.php#location-section" class="btn btn-primary btn-sm" style="white-space:nowrap;">
      Set Location Pin &rarr;
    </a>
  </div>
</div>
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
      <div style="font-size:0.88rem;color:var(--text-secondary);display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:0.35rem;">
        <span id="activeJobScheduledAt"><?= $activeJob ? date('D, M j · g:i A', strtotime($activeJob['scheduled_at'])) : '' ?></span>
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

  <!-- Quick Action Buttons -->
  <div class="active-job-quick-actions">
    <a href="<?= BASE_URL ?>/chat.php<?= $activeJob ? '?booking_id=' . (int)$activeJob['id'] : '' ?>" id="btnActiveJobChat" class="btn btn-secondary btn-sm">
      <?= svgIcon('message', 16) ?> Start Chat
    </a>
    
    <?php if ($activeJob): ?>
      <?php if ($activeJob['status'] === 'accepted' && empty($activeJob['travel_started_at'])): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;flex:1 1 auto;">
        <input type="hidden" name="action" value="start_travel"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary btn-sm" style="width:100%" data-confirm="Start travelling to client location?">
          <?= svgIcon('map', 16) ?> Mark En Route
        </button>
      </form>
      <?php elseif ($activeJob['status'] === 'accepted' && !empty($activeJob['travel_started_at'])): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;flex:1 1 auto;">
        <input type="hidden" name="action" value="mark_arrived"><input type="hidden" name="id" value="<?= (int)$activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary btn-sm" style="width:100%" data-confirm="Mark yourself as arrived at the address?">
          <?= svgIcon('checkmark', 16) ?> Mark as Arrived
        </button>
      </form>
      <?php elseif ($activeJob['status'] === 'arrived'): ?>
      <form method="POST" action="<?= BASE_URL ?>/api/booking.php" style="display:inline;flex:1 1 auto;">
        <input type="hidden" name="action" value="start"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary btn-sm" style="width:100%" data-confirm="Start service now?">
          <?= svgIcon('wrench', 16) ?> Mark In Progress
        </button>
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
        </div>
        <input type="file" id="proofInput" name="proof_image" accept="image/*" style="display:none" form="completeForm" onchange="handlePhotoSelection(this)">
        <form method="POST" action="<?= BASE_URL ?>/api/booking.php" id="completeForm" style="display:none;margin-top:.75rem" enctype="multipart/form-data">
          <input type="hidden" name="action" value="complete"><input type="hidden" name="id" value="<?= $activeJob['id'] ?>"><input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <button type="submit" class="btn btn-secondary btn-sm" style="width:100%"><?= svgIcon('checkmark', 16) ?> Complete Job</button>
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

<?php if ($pendingBookings): ?>
<div class="alert alert-warning" role="status">
  <?= count($pendingBookings) ?> booking request<?= count($pendingBookings) === 1 ? '' : 's' ?> waiting for your response.
  <a href="#incoming-requests" style="font-weight:700;text-decoration:underline">Review requests</a>
</div>
<?php endif; ?>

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
      <div style="display:flex;align-items:center;gap:.75rem">
        <span data-status="<?= e($appointment['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $appointment['status']))) ?></span>
        <a href="<?= e($appointmentMapUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-ghost btn-sm">Open route ↗</a>
        <button type="button" onclick="fileComplaint(<?= (int)$appointment['id'] ?>, '<?= e(addslashes($appointment['cat_name'])) ?>')" class="btn btn-ghost btn-sm" style="color:var(--color-danger);border:1px solid var(--border);" title="Report Dispute / Customer Issue">
          <?= svgIcon('alert', 12) ?> Dispute
        </button>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<!-- Pending Booking Requests -->
<div class="card mb-3" id="incoming-requests">
  <div class="flex-between mb-2">
    <h3>Incoming Requests <span class="badge badge-warning"><?= count($pendingBookings) ?></span></h3>
  </div>
  <?php if (empty($pendingBookings)): ?>
  <div class="empty-state" style="padding:2rem">
    <div class="icon"><?= svgIcon('clipboard', 48, 'icon-xl') ?></div>
    <h3>No pending requests</h3>
    <p>New requests appear here whether they arrive while you are online or as advance requests while offline.</p>
  </div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:1rem">
    <?php foreach ($pendingBookings as $b): ?>
    <div class="booking-card">
      <div class="booking-header">
        <div>
          <h4 style="display:flex;align-items:center;gap:6px;"><?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 16) ?> <?= e($b['cat_name']) ?></h4>
          <div class="booking-meta">
            By <?= e($b['customer_name']) ?> · <?= date('M d, Y g:i A', strtotime($b['scheduled_at'])) ?>
          </div>
          <?php if (!empty($b['is_advance_booking'])): ?><div class="badge badge-warning" style="display:inline-flex;margin-top:.4rem">Advance request · Pending Worker Confirmation</div><?php endif; ?>
          <?php if (strtotime($b['scheduled_at']) <= time() + 86400): ?><strong style="display:inline-block;margin-top:.4rem;color:var(--color-warning)">Needs prompt response</strong><?php endif; ?>
          <div class="booking-meta" style="display:flex;align-items:center;gap:4px;"><?= svgIcon('pin', 14) ?> <?= e($b['address']) ?></div>
          <?php if ($b['notes']): ?>
          <div style="margin-top:.5rem;font-size:.85rem;color:var(--text-secondary)">"<?= e($b['notes']) ?>"</div>
          <?php endif; ?>
        </div>
        <span data-status="pending"><?= !empty($b['is_advance_booking']) ? 'Pending Worker Confirmation' : 'Pending' ?></span>
      </div>
      <div class="booking-actions">
        <button type="button" onclick="acceptBooking(<?= $b['id'] ?>, '<?= csrf() ?>')" class="btn btn-secondary btn-sm"><?= svgIcon('checkmark', 16, 'icon-sm') ?> Accept</button>
        <button type="button" onclick="rescheduleBooking(<?= $b['id'] ?>, '<?= csrf() ?>')" class="btn btn-warning btn-sm" style="color:var(--text-primary);background:rgba(245,158,11,0.2);border-color:rgba(245,158,11,0.5)"><?= svgIcon('calendar', 16, 'icon-sm') ?> Reschedule</button>
        <button type="button" onclick="declineBooking(<?= $b['id'] ?>, '<?= csrf() ?>', '<?= addslashes(e($b['customer_name'])) ?>')" class="btn btn-danger btn-sm"><?= svgIcon('x-mark', 16, 'icon-sm') ?> Decline</button>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $b['id'] ?>" class="btn btn-ghost btn-sm"><?= svgIcon('message', 16, 'icon-sm') ?> Message</a>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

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
    <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;padding:.65rem 0;border-top:1px solid var(--border)">
      <div>
        <strong><?= date('D, M j · g:i A', strtotime($job['scheduled_at'])) ?> · <?= e($job['cat_name']) ?></strong>
        <div style="font-size:.875rem;color:var(--text-secondary)"><?= e($job['customer_name']) ?> · <?= e($job['address']) ?></div>
      </div>
      <div style="display:flex;align-items:center;gap:.75rem">
        <span data-status="<?= e($job['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $job['status']))) ?></span>
        <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= (int)$job['id'] ?>" class="btn btn-ghost btn-sm">Message</a>
        <button type="button" onclick="fileComplaint(<?= (int)$job['id'] ?>, '<?= e(addslashes($job['cat_name'])) ?>')" class="btn btn-ghost btn-sm" style="color:var(--color-danger);border:1px solid var(--border);" title="Report Dispute / Customer Issue">
          <?= svgIcon('alert', 12) ?> Dispute
        </button>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

</div><!-- /#idleDashboardWidgets -->

<script>
// GPS Location Update
const activeTravelBookingId = <?= $activeTravelBookingId ?>;
if (navigator.geolocation && (<?= $wp['is_available'] ? 'true' : 'false' ?> || activeTravelBookingId > 0)) {
  let gpsPollTimer = null;
  let gpsRequestInFlight = false;
  let gpsFailures = 0;
  function sendLocation() {
    if (gpsRequestInFlight) return;
    gpsRequestInFlight = true;
    navigator.geolocation.getCurrentPosition(async pos => {
      try {
      const gpsPayload = {
        lat: pos.coords.latitude,
        lng: pos.coords.longitude,
        accuracy: pos.coords.accuracy,
        timestamp: pos.timestamp,
        csrf_token: '<?= csrf() ?>'
      };
      if (activeTravelBookingId > 0) gpsPayload.booking_id = activeTravelBookingId;
      const response = await fetch('<?= BASE_URL ?>/api/geofence.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(gpsPayload)
      });
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.error || 'Location update failed.');
      gpsFailures = 0;
      } catch (error) {
        gpsFailures++;
        console.error('Worker GPS update failed:', error);
      } finally {
        gpsRequestInFlight = false;
        scheduleLocationPoll();
      }
    }, error => {
      gpsRequestInFlight = false;
      gpsFailures++;
      console.error('Worker GPS unavailable:', error);
      scheduleLocationPoll();
    }, { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
  }
  function scheduleLocationPoll() {
    if (gpsFailures >= 5) {
      console.error('Worker GPS updates stopped after repeated failures.');
      return;
    }
    gpsPollTimer = setTimeout(sendLocation, Math.min(<?= LOCATION_POLL_INTERVAL * 1000 ?> * (2 ** gpsFailures), 60000));
  }
  sendLocation();
  window.addEventListener('pagehide', () => {
    if (gpsPollTimer !== null) clearTimeout(gpsPollTimer);
  }, { once: true   });
} else if (!navigator.geolocation) {
  console.error('This browser does not support GPS location.');
}

const activeJobId = <?= $activeJob ? (int)$activeJob['id'] : 0 ?>;
if (activeJobId > 0) {
  let bookingStatusFailures = 0;
  let bookingStatusTimer = null;
  const bookingRefreshStatus = document.getElementById('bookingRefreshStatus');
  async function refreshActiveBookingStatus() {
    try {
      const response = await fetch('<?= BASE_URL ?>/api/booking_status.php?id=' + activeJobId, { cache: 'no-store' });
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.error || 'Booking status refresh failed.');
      bookingStatusFailures = 0;
      if (result.status && result.status !== <?= json_encode($activeJob['status'] ?? '') ?>) {
        window.location.reload();
        return;
      }
      if (bookingRefreshStatus) bookingRefreshStatus.textContent = '';
    } catch (error) {
      bookingStatusFailures++;
      if (bookingRefreshStatus) {
        bookingRefreshStatus.textContent = bookingStatusFailures >= 5
          ? 'Booking status refresh stopped after repeated errors. Reload this page to retry.'
          : 'Could not refresh booking status; retrying.';
      }
    }
    if (bookingStatusFailures < 5) {
      bookingStatusTimer = setTimeout(refreshActiveBookingStatus, Math.min(30000 * (2 ** bookingStatusFailures), 60000));
    }
  }
  bookingStatusTimer = setTimeout(refreshActiveBookingStatus, 30000);
  window.addEventListener('pagehide', () => {
    if (bookingStatusTimer !== null) clearTimeout(bookingStatusTimer);
  }, { once: true });
}

// Reschedule Booking
async function rescheduleBooking(id, csrf) {
    const minDate = '<?= date('Y-m-d') ?>';
    const maxDate = '<?= date('Y-m-d', strtotime('+30 days')) ?>';
    const { value: datetime } = await SwalDark.fire({
        title: 'Propose Reschedule',
        html: `
            <div style="margin-bottom:12px;text-align:left;font-size:0.875rem;color:var(--text-secondary);">
                Select a standard date and 2-hour appointment slot to propose to the customer:
            </div>
            <div style="display:flex;flex-direction:column;gap:10px;text-align:left;">
                <div>
                    <label style="font-size:0.75rem;font-weight:600;text-transform:uppercase;color:var(--text-muted);display:block;margin-bottom:4px;">Date</label>
                    <input type="date" id="resched-date" class="form-control" min="${minDate}" max="${maxDate}" value="${minDate}">
                </div>
                <div>
                    <label style="font-size:0.75rem;font-weight:600;text-transform:uppercase;color:var(--text-muted);display:block;margin-bottom:4px;">Standard Start Slot (2-Hour Duration)</label>
                    <select id="resched-slot" class="form-control">
                        <option value="08:00">08:00 AM – 10:00 AM</option>
                        <option value="10:00">10:00 AM – 12:00 PM</option>
                        <option value="13:00">01:00 PM – 03:00 PM</option>
                        <option value="15:00">03:00 PM – 05:00 PM</option>
                        <option value="17:00">05:00 PM – 07:00 PM</option>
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
<script src="<?= BASE_URL ?>/assets/js/worker_dashboard.js"></script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
