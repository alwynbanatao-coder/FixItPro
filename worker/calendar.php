<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingPricing.php';
requireLogin(ROLE_WORKER);
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();

// ── Handle availability note save ──────────────────────────
$successMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_availability') {
  verifyCsrf();
  $availableValue = (string)($_POST['available'] ?? '');
  if (!in_array($availableValue, ['0', '1'], true)) {
    http_response_code(400);
    exit('Invalid availability value.');
  }
  $newAvail = (int)$availableValue;
  if ($newAvail === 1 && (empty($user['email_verified_at']) || !$user['is_verified'])) {
    flash('error', 'Please verify your email and wait for admin approval before going online.');
    redirect('/worker/calendar.php');
  }
  $pdo->prepare('UPDATE worker_profiles SET is_available=? WHERE user_id=?')->execute([$newAvail, $user['id']]);
  flash('success', $newAvail ? 'You are now Online — ready to receive bookings!' : 'You are now Offline.');
  redirect('/worker/calendar.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_schedule') {
    verifyCsrf();
    $note = trim($_POST['schedule_note'] ?? '');
    $pdo->prepare('UPDATE worker_profiles SET availability_note=? WHERE user_id=?')->execute([$note, $user['id']]);
    $wp = getCurrentWorkerProfile();
    $successMsg = 'Schedule note updated.';
}

  if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_worker_schedule') {
    verifyCsrf();
    $workingDays = array_values(array_unique(array_filter(array_map('intval', $_POST['working_days'] ?? []), fn($day) => $day >= 0 && $day <= 6)));
    $startTimes = $_POST['start_time'] ?? [];
    $endTimes = $_POST['end_time'] ?? [];
    $validSchedule = count($workingDays) > 0;
    foreach ($workingDays as $day) {
      $start = (string)($startTimes[$day] ?? '');
      $end = (string)($endTimes[$day] ?? '');
      if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) || $start >= $end) {
        $validSchedule = false;
        break;
      }
    }
    if (!$validSchedule) {
      flash('error', 'Choose at least one working day and valid start/end hours.');
      redirect('/worker/calendar.php');
    }

    $pdo->beginTransaction();
    try {
      $profileLock = $pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
      $profileLock->execute([(int)$user['id']]);
      $lockedProfileId = (int)$profileLock->fetchColumn();
      if ($lockedProfileId <= 0) {
        throw new RuntimeException('Worker profile not found.');
      }

      $pendingExpiryHours = defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24;
      $futureBkStmt = $pdo->prepare("
        SELECT id, scheduled_at, estimated_duration_hours FROM bookings
        WHERE worker_id = ?
          AND scheduled_at >= NOW()
          AND (
            status IN ('accepted', 'arrived', 'in_progress', 'reschedule_requested', 'overdue')
            OR (status='pending' AND (
              (pending_expires_at IS NOT NULL AND pending_expires_at > NOW())
              OR (pending_expires_at IS NULL AND created_at > DATE_SUB(NOW(), INTERVAL ? HOUR))
            ))
          )
      ");
      $futureBkStmt->execute([(int)$user['id'], $pendingExpiryHours]);
      $futureBookings = $futureBkStmt->fetchAll();

      foreach ($futureBookings as $fb) {
        $fbTs = strtotime($fb['scheduled_at']);
        $day = (int)date('w', $fbTs);
        $fbStart = date('H:i', $fbTs);
        $fbEnd = date('H:i', $fbTs + (int)(BookingPricing::reservationHours($fb) * 3600));

        if (!in_array($day, $workingDays, true)) {
          throw new DomainException("Cannot update weekly hours: You have an active booking on " . date('M d, Y', $fbTs) . " (" . date('g:i A', $fbTs) . ") on a day being marked non-working. Please resolve or reschedule this appointment first.");
        }

        $newStart = (string)($startTimes[$day] ?? '08:00');
        $newEnd = (string)($endTimes[$day] ?? '18:00');
        if ($fbStart < $newStart || $fbTs + (int)(BookingPricing::reservationHours($fb) * 3600) > strtotime(date('Y-m-d', $fbTs) . ' ' . $newEnd . ':00')) {
          throw new DomainException("Cannot update weekly hours: Your active appointment on " . date('M d, Y', $fbTs) . " (" . date('g:i A', $fbTs) . ") falls outside your proposed working hours ({$newStart} - {$newEnd}). Please resolve or reschedule this appointment first.");
        }
      }

      $saveDay = $pdo->prepare('INSERT INTO worker_schedule (worker_id, weekday, is_working, start_time, end_time) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE is_working=VALUES(is_working), start_time=VALUES(start_time), end_time=VALUES(end_time)');
      for ($day = 0; $day <= 6; $day++) {
        $isWorking = in_array($day, $workingDays, true);
        $start = $isWorking ? $startTimes[$day] : '08:00';
        $end = $isWorking ? $endTimes[$day] : '18:00';
        $saveDay->execute([$lockedProfileId, $day, $isWorking ? 1 : 0, $start . ':00', $end . ':00']);
      }
      $pdo->commit();
      flash('success', 'Your weekly working hours were updated.');
    } catch (DomainException $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      flash('error', $exception->getMessage());
      redirect('/worker/calendar.php');
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $exception;
    }
    redirect('/worker/calendar.php');
  }
  $scheduleStmt = $pdo->prepare('SELECT weekday, is_working, start_time, end_time FROM worker_schedule WHERE worker_id=? ORDER BY weekday');
  $scheduleStmt->execute([$wp['id']]);
  $scheduleRows = [];
  foreach ($scheduleStmt->fetchAll() as $row) $scheduleRows[(int)$row['weekday']] = $row;
  $dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

// ── Fetch bookings for calendar ─────────────────────────────
$stmt = $pdo->prepare("
    SELECT b.id, b.scheduled_at, b.estimated_duration_hours, b.status, c.name AS cat_name, u.name AS customer_name
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.customer_id = u.id
    WHERE b.worker_id = ? AND b.status IN ('pending', 'accepted', 'arrived', 'in_progress', 'completed', 'overdue')
");
$stmt->execute([$user['id']]);
$bookings = $stmt->fetchAll();

$events = [];
foreach ($bookings as $b) {
    $color = match($b['status']) {
      'pending'    => '#d97706',
        'completed'  => '#10b981',
        'in_progress'=> '#f59e0b',
        'arrived'    => '#f59e0b',
        'accepted'   => '#3b82f6',
        default      => '#8b5cf6',
    };
    $events[] = [
        'id'    => $b['id'],
        'title' => $b['cat_name'] . ' — ' . $b['customer_name'],
        'start' => date('Y-m-d\TH:i:s', strtotime($b['scheduled_at'])),
        'end' => date('Y-m-d\TH:i:s', strtotime($b['scheduled_at']) + (int)(BookingPricing::reservationHours($b) * 3600)),
        'color' => $color,
        'url'   => BASE_URL . '/worker/dashboard.php',
    ];
}

$pageTitle = 'My Schedule';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('calendar', 28) ?> Schedule &amp; Availability</h1>
    <p>Manage your calendar and online status.</p>
  </div>
</div>

<?php if ($successMsg): ?><div class="alert alert-success"><?= e($successMsg) ?></div><?php endif; ?>
<?php $flash = getFlash('success'); if ($flash): ?><div class="alert alert-success"><?= e($flash) ?></div><?php endif; ?>

<div class="calendar-layout">

  <!-- ── Full Calendar ─────────────────────────────────── -->
  <div class="card" style="padding:1.5rem">
    <div id="calendar"></div>
  </div>

  <!-- ── Right Panel ───────────────────────────────────── -->
  <div style="display:flex;flex-direction:column;gap:1.25rem">

    <!-- Availability Status Card -->
    <div class="card">
      <h4 style="margin-bottom:1rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('radio', 18) ?> Availability Status</h4>
      <div style="display:flex;flex-direction:column;gap:.75rem">
        <div style="display:flex;align-items:center;justify-content:space-between;padding:.875rem;border-radius:var(--radius-md);border:1px solid <?= $wp['is_available'] ? 'rgba(16,185,129,.4)' : 'var(--border)' ?>;background:<?= $wp['is_available'] ? 'rgba(16,185,129,.06)' : 'var(--bg-secondary)' ?>">
          <div>
            <div style="font-weight:600;font-size:.9rem;color:<?= $wp['is_available'] ? 'var(--color-secondary)' : 'var(--text-muted)' ?>">
              <?= $wp['is_available'] ? '<span style="display:inline-flex;align-items:center;gap:6px;">' . svgIconColored('dot', '#10B981', 14) . ' Online</span>' : '<span style="display:inline-flex;align-items:center;gap:6px;">' . svgIconColored('dot', '#8B949E', 14) . ' Offline</span>' ?>
            </div>
            <div style="font-size:.75rem;color:var(--text-muted);margin-top:.2rem">
              <?= $wp['is_available'] ? 'Discoverable; immediate requests depend on your bookings' : 'Discoverable at your saved service location' ?>
            </div>
          </div>
          <form method="POST" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="action" value="toggle_availability"><input type="hidden" name="available" value="<?= $wp['is_available'] ? 0 : 1 ?>">
            <button type="submit" class="btn btn-sm <?= $wp['is_available'] ? 'btn-danger' : 'btn-secondary' ?>"><?= $wp['is_available'] ? 'Go Offline' : 'Go Online' ?></button>
          </form>
        </div>
      </div>
    </div>

    <div class="card working-hours-card">
      <h4 style="margin-bottom:.4rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('calendar', 18) ?> Working Days &amp; Hours</h4>
      <p style="font-size:.78rem;color:var(--text-muted);margin-bottom:.85rem">Available appointment starts follow the system’s listed time slots within these hours.</p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="save_worker_schedule">
        <div class="schedule-list">
          <?php foreach ($dayNames as $day => $dayName):
            $row = $scheduleRows[$day] ?? ['is_working' => 1, 'start_time' => '08:00:00', 'end_time' => '18:00:00'];
            $isWorking = !empty($row['is_working']);
          ?>
          <div class="schedule-day-row <?= $isWorking ? '' : 'is-off' ?>" id="schedule-row-<?= $day ?>">
            <label class="schedule-day-label">
              <input type="checkbox" name="working_days[]" value="<?= $day ?>" <?= $isWorking ? 'checked' : '' ?> onchange="this.closest('.schedule-day-row').classList.toggle('is-off', !this.checked)">
              <span><?= $dayName ?></span>
            </label>
            <div class="schedule-day-times">
              <input aria-label="<?= $dayName ?> start time" type="time" name="start_time[<?= $day ?>]" value="<?= e(substr($row['start_time'], 0, 5)) ?>" class="schedule-time-picker">
              <span class="schedule-time-sep">–</span>
              <input aria-label="<?= $dayName ?> end time" type="time" name="end_time[<?= $day ?>]" value="<?= e(substr($row['end_time'], 0, 5)) ?>" class="schedule-time-picker">
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <button type="submit" class="btn btn-primary btn-full" style="margin-top:.85rem">Save Working Hours</button>
      </form>
    </div>

    <!-- Legend -->
    <div class="card">
      <h4 style="margin-bottom:.875rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('pin', 18) ?> Legend</h4>
      <div style="display:flex;flex-direction:column;gap:.625rem;font-size:.85rem">
        <?php
        $legend = [
          ['color'=>'#3b82f6','label'=>'Accepted — upcoming job'],
          ['color'=>'#f59e0b','label'=>'Arrived / In Progress'],
          ['color'=>'#10b981','label'=>'Completed'],
        ];
        foreach ($legend as $l): ?>
        <div style="display:flex;align-items:center;gap:.625rem">
          <span style="width:12px;height:12px;border-radius:3px;background:<?= $l['color'] ?>;flex-shrink:0"></span>
          <span style="color:var(--text-secondary)"><?= $l['label'] ?></span>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- Schedule Note -->
    <div class="card">
      <h4 style="margin-bottom:.875rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('edit', 18) ?> Availability Note</h4>
      <p style="font-size:.8rem;color:var(--text-muted);margin-bottom:.875rem">Leave a note about your schedule or availability hours. Customers see this on your profile.</p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action" value="save_schedule">
        <div style="display:flex;gap:4px;flex-wrap:wrap;margin-bottom:0.5rem;">
          <button type="button" class="btn btn-ghost btn-sm" style="font-size:0.75rem;padding:2px 8px;border:1px solid var(--border);" onclick="document.getElementById('scheduleNoteText').value='Available Mon–Sat, 8:00 AM – 5:00 PM. Closed on Sundays.'">Mon–Sat 8–5</button>
          <button type="button" class="btn btn-ghost btn-sm" style="font-size:0.75rem;padding:2px 8px;border:1px solid var(--border);" onclick="document.getElementById('scheduleNoteText').value='Available Monday to Friday, 8:00 AM – 5:00 PM. Weekends off.'">Weekdays 8–5</button>
          <button type="button" class="btn btn-ghost btn-sm" style="font-size:0.75rem;padding:2px 8px;border:1px solid var(--border);" onclick="document.getElementById('scheduleNoteText').value='Open 7 days a week for scheduled and emergency repairs.'">7 Days a Week</button>
        </div>
        <textarea id="scheduleNoteText" name="schedule_note" class="form-control" rows="4"
                  placeholder="e.g. Available Mon–Sat, 8AM–6PM. Closed on holidays."
                  style="font-size:.875rem"><?= e($wp['availability_note'] ?? '') ?></textarea>
        <button type="submit" class="btn btn-primary btn-full mt-2" style="margin-top:.75rem">Save Note</button>
      </form>
    </div>


  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/fullcalendar@6.1.15/index.global.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const calendarEl = document.getElementById('calendar');
  const calendar = new FullCalendar.Calendar(calendarEl, {
    initialView: 'dayGridMonth',
    height: 600,
    headerToolbar: {
      left: 'prev,next today',
      center: 'title',
      right: 'dayGridMonth,timeGridWeek,timeGridDay,listWeek'
    },
    eventTimeFormat: {
      hour: 'numeric',
      minute: '2-digit',
      meridiem: 'short'  // shows "AM" / "PM" properly
    },
    events: <?= json_encode($events) ?>,
    eventClick: function (info) {
      if (info.event.url) {
        window.location.href = info.event.url;
        info.jsEvent.preventDefault();
      }
    }
  });
  calendar.render();
});
</script>

<style>
.fc { font-family: inherit; }
.fc .fc-toolbar-title { font-size: 1.375rem; font-weight: 600; color: var(--text-primary); }
.fc-theme-standard td, .fc-theme-standard th { border-color: var(--border); }
.fc-theme-standard .fc-scrollgrid { border-color: var(--border); }
.fc .fc-button-primary { background-color: var(--color-primary); border-color: var(--color-primary); }
.fc .fc-button-primary:not(:disabled):active,
.fc .fc-button-primary:not(:disabled).fc-button-active,
.fc .fc-button-primary:hover { background-color: #1d4ed8; border-color: #1d4ed8; }
.fc .fc-daygrid-day-number { color: var(--text-secondary); }
.fc .fc-col-header-cell-cushion { color: var(--text-muted); font-size: .8rem; text-transform: uppercase; }
.fc .fc-day-today { background: rgba(59,130,246,.06) !important; }
.fc .fc-event { border-radius: 4px; font-size: .78rem; }
</style>

<?php include __DIR__ . '/../includes/footer.php'; ?>
