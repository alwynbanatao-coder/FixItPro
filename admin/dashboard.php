<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
requireLogin(ROLE_ADMIN);
$user = getCurrentUser();
$pdo  = getDB();

$stats = $pdo->query("
    SELECT
      (SELECT COUNT(*) FROM users WHERE role='customer' AND is_active=1) AS active_customers,
      (SELECT COUNT(*) FROM users WHERE role='worker' AND is_active=1)   AS active_workers,
      (SELECT COUNT(*) FROM users WHERE is_active=1 AND role IN ('customer','worker')) AS active_users,
      (SELECT COUNT(*) FROM bookings)                    AS total_bookings,
      (SELECT COUNT(*) FROM bookings WHERE status='completed') AS completed,
      (SELECT COUNT(*) FROM bookings WHERE status='pending')   AS pending,
      (SELECT COUNT(*) FROM bookings WHERE status IN ('arrived','in_progress')) AS active_jobs,
      (SELECT COALESCE(SUM(total_price),0) FROM bookings WHERE status='completed') AS revenue
")->fetch();

$pendingVerifications = (int)$pdo->query("
    SELECT 
      (SELECT COUNT(*) FROM worker_verifications WHERE status='pending') +
      (SELECT COUNT(*) FROM worker_certifications WHERE status='pending') +
      (SELECT COUNT(*) FROM portfolio_images WHERE status='pending')
")->fetchColumn();

$openComplaints = (int)$pdo->query("
    SELECT COUNT(*) FROM complaints WHERE status IN ('open','under_review')
")->fetchColumn();

$needsAttention = $pdo->query("
    SELECT b.id, b.scheduled_at, b.status, b.started_at,
           c.name AS service_name, customer.name AS customer_name, worker.name AS worker_name,
           'accepted_no_arrival' AS attention_type
    FROM bookings b
    JOIN categories c ON c.id = b.category_id
    JOIN users customer ON customer.id = b.customer_id
    JOIN users worker ON worker.id = b.worker_id
    WHERE b.status='accepted'
      AND b.scheduled_at <= DATE_SUB(NOW(), INTERVAL 2 HOUR)
      AND b.arrival_method IS NULL
      AND b.arrival_verified_at IS NULL
      AND NOT EXISTS (
          SELECT 1 FROM booking_arrival_requests ar
          WHERE ar.booking_id=b.id AND ar.status='approved'
      )
    UNION ALL
    SELECT b.id, b.scheduled_at, b.status, b.started_at,
           c.name AS service_name, customer.name AS customer_name, worker.name AS worker_name,
           'in_progress_over_8h' AS attention_type
    FROM bookings b
    JOIN categories c ON c.id = b.category_id
    JOIN users customer ON customer.id = b.customer_id
    JOIN users worker ON worker.id = b.worker_id
    WHERE b.status='in_progress'
      AND b.started_at IS NOT NULL
      AND b.started_at < DATE_SUB(NOW(), INTERVAL 8 HOUR)
    ORDER BY scheduled_at ASC
")->fetchAll(PDO::FETCH_ASSOC);

$actionRequiredCount = $pendingVerifications + $openComplaints;

    // Six complete calendar-month buckets, including the current month.
$trend = $pdo->query("
    SELECT DATE_FORMAT(created_at,'%Y-%m') AS mo, COUNT(*) AS cnt
        FROM bookings
        WHERE created_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
      AND created_at < DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)
    GROUP BY mo ORDER BY mo
")->fetchAll();
$trendByMonth = array_column($trend, 'cnt', 'mo');
$trendLabels = [];
$trendCounts = [];
for ($monthOffset = 5; $monthOffset >= 0; $monthOffset--) {
  $month = date('Y-m', strtotime('-' . $monthOffset . ' months', strtotime(date('Y-m-01'))));
  $trendLabels[] = date('M Y', strtotime($month . '-01'));
  $trendCounts[] = (int)($trendByMonth[$month] ?? 0);
}

// Top workers (active, verified, with at least 1 completed job, ordered by performance)
$topWorkers = $pdo->query("
    SELECT 
        u.id,
        u.name,
        job_stats.total_jobs,
        job_stats.completed_value,
        COALESCE(rev_stats.avg_rating, 0) AS avg_rating
    FROM users u
    JOIN worker_profiles wp ON wp.user_id = u.id
    JOIN (
        SELECT 
            worker_id,
            COUNT(*) AS total_jobs,
            COALESCE(SUM(total_price), 0) AS completed_value
        FROM bookings
        WHERE status = 'completed'
        GROUP BY worker_id
    ) job_stats ON job_stats.worker_id = u.id
    LEFT JOIN (
        SELECT 
            worker_id,
            ROUND(AVG(rating), 2) AS avg_rating
        FROM reviews
        WHERE is_hidden = 0
        GROUP BY worker_id
    ) rev_stats ON rev_stats.worker_id = u.id
    WHERE u.role = 'worker' AND u.is_active = 1 AND u.is_verified = 1 AND job_stats.total_jobs > 0
    ORDER BY job_stats.total_jobs DESC, avg_rating DESC, job_stats.completed_value DESC
    LIMIT 5
")->fetchAll();

// Popular services
$popularServices = $pdo->query("
    SELECT c.name, c.icon, COUNT(*) AS cnt
    FROM bookings b JOIN categories c ON b.category_id=c.id
    WHERE b.status='completed'
    GROUP BY c.id ORDER BY cnt DESC LIMIT 6
")->fetchAll();

// Recent bookings
$recentBookings = $pdo->query("
    SELECT b.id, b.status, b.created_at,
           cu.name AS customer, wu.name AS worker, c.name AS service, c.icon
    FROM bookings b
    JOIN users cu ON b.customer_id=cu.id
    JOIN users wu ON b.worker_id=wu.id
    JOIN categories c ON b.category_id=c.id
    ORDER BY b.created_at DESC LIMIT 8
")->fetchAll();
$recentAdminActions = $pdo->query("
  SELECT a.action, a.target_type, a.target_id, a.reason, a.created_at, u.name AS admin_name
  FROM admin_audit_log a
  JOIN users u ON u.id=a.admin_id
  ORDER BY a.created_at DESC LIMIT 6
")->fetchAll();

$pageTitle = 'Admin Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>System Dashboard</h1><p>Overview of all platform activity.</p></div>
  <span style="font-size:.8rem;color:var(--text-muted)">Last updated: <?= date('M d, Y g:i A') ?></span>
</div>

<!-- ── 4 High-Impact Consolidated KPI Cards ────────────── -->
<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
  
  <!-- 1. Gross Revenue / Volume -->
  <a class="kpi-card" href="<?= BASE_URL ?>/admin/bookings.php?status=completed" style="text-decoration:none;color:inherit">
    <div class="kpi-info">
      <span class="kpi-label">Gross Revenue / Volume</span>
      <span class="kpi-value">₱<?= number_format($stats['revenue'], 0) ?></span>
      <span class="kpi-change up">▲ <?= $stats['completed'] ?> completed jobs</span>
    </div>
    <div class="kpi-icon yellow"><?= svgIcon('money', 28) ?></div>
  </a>

  <!-- 2. Total Bookings (with active/pending sub-badge) -->
  <a class="kpi-card" href="<?= BASE_URL ?>/admin/bookings.php" style="text-decoration:none;color:inherit">
    <div class="kpi-info">
      <span class="kpi-label">Total Bookings</span>
      <span class="kpi-value"><?= number_format($stats['total_bookings']) ?></span>
      <span class="kpi-change" style="color:var(--text-muted);font-weight:600;">
        <?= $stats['active_jobs'] ?> active · <?= $stats['pending'] ?> pending
      </span>
    </div>
    <div class="kpi-icon blue"><?= svgIcon('clipboard', 28) ?></div>
  </a>

  <!-- 3. Action Required (Combines: X Pending Verifications + Y Open Complaints) -->
  <div class="kpi-card" style="<?= $actionRequiredCount > 0 ? 'border:1px solid rgba(239,68,68,0.4);background:rgba(239,68,68,0.03);' : '' ?>">
    <div class="kpi-info">
      <span class="kpi-label" style="<?= $actionRequiredCount > 0 ? 'color:#EF4444;font-weight:700;' : '' ?>">Action Required</span>
      <span class="kpi-value" style="<?= $actionRequiredCount > 0 ? 'color:#EF4444;' : '' ?>"><?= number_format($actionRequiredCount) ?></span>
      <a class="kpi-change" href="<?= BASE_URL ?>/admin/verifications.php?status=pending"><?= number_format($pendingVerifications) ?> Pending Verifications</a>
      <a class="kpi-change" href="<?= BASE_URL ?>/admin/complaints.php?status=unresolved"><?= number_format($openComplaints) ?> Open Complaints</a>
    </div>
    <div class="kpi-icon <?= $actionRequiredCount > 0 ? 'purple' : 'blue' ?>"><?= svgIcon('siren', 28) ?></div>
  </div>

  <!-- 4. Active Workers / Users -->
  <a class="kpi-card" href="<?= BASE_URL ?>/admin/users.php?status=active" style="text-decoration:none;color:inherit">
    <div class="kpi-info">
      <span class="kpi-label">Active Workers / Users</span>
      <span class="kpi-value"><?= number_format($stats['active_users']) ?></span>
      <span class="kpi-change" style="color:var(--text-muted);font-weight:600;">
        <?= $stats['active_workers'] ?> Workers · <?= $stats['active_customers'] ?> Customers
      </span>
    </div>
    <div class="kpi-icon green"><?= svgIcon('users', 28) ?></div>
  </a>

</div>

<section class="card mb-3" aria-labelledby="needs-attention-title">
  <div class="flex-between mb-2">
    <h2 id="needs-attention-title" style="font-size:1.1rem;margin:0">Needs attention <span class="badge <?= $needsAttention ? 'badge-danger' : 'badge-neutral' ?>"><?= count($needsAttention) ?></span></h2>
    <a href="<?= BASE_URL ?>/admin/bookings.php" class="btn btn-ghost btn-sm">Booking oversight</a>
  </div>
  <?php if (!$needsAttention): ?>
    <p style="margin:0;color:var(--text-muted)">No accepted bookings without recorded arrival over two hours late, or jobs in progress over eight hours.</p>
  <?php else: ?>
    <div class="table-wrapper">
      <table>
        <thead><tr><th>Booking</th><th>Reason</th><th>Service</th><th>Customer</th><th>Worker</th><th>Scheduled</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($needsAttention as $booking): ?>
          <tr>
            <td><a href="<?= BASE_URL ?>/admin/bookings.php?search=<?= (int)$booking['id'] ?>">#<?= (int)$booking['id'] ?></a></td>
            <td><?= $booking['attention_type'] === 'accepted_no_arrival' ? 'Accepted · no arrival recorded · over 2 hours late' : 'In progress · over 8 hours' ?></td>
            <td><?= e($booking['service_name']) ?></td>
            <td><?= e($booking['customer_name']) ?></td>
            <td><?= e($booking['worker_name']) ?></td>
            <td><?= e(date('M d, Y g:i A', strtotime($booking['scheduled_at']))) ?></td>
            <td>
              <?php if ($booking['status'] === 'accepted'): ?>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php">
                <input type="hidden" name="action" value="cancel">
                <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <button type="submit" class="btn btn-sm btn-danger" data-confirm-danger="Cancel accepted booking #<?= (int)$booking['id'] ?>?">Cancel booking</button>
              </form>
              <?php else: ?>
              <form method="POST" action="<?= BASE_URL ?>/api/booking.php" enctype="multipart/form-data" style="display:grid;gap:.35rem;min-width:150px">
                <input type="hidden" name="action" value="complete">
                <input type="hidden" name="id" value="<?= (int)$booking['id'] ?>">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="file" name="proof_image" accept="image/jpeg,image/png,image/webp" required aria-label="Completed work photo for booking #<?= (int)$booking['id'] ?>">
                <button type="submit" class="btn btn-sm btn-primary">Complete with proof</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Charts Row -->
<div class="admin-charts-row">
  <div class="chart-card">
    <h3>Bookings by Month · <?= e($trendLabels[0]) ?> to <?= e($trendLabels[count($trendLabels)-1]) ?></h3>
    <div class="chart-wrap"><canvas id="trendChart"></canvas></div>
  </div>
  <div class="chart-card">
    <h3>Completed Services · All Time</h3>
    <div class="chart-wrap"><canvas id="serviceChart"></canvas></div>
  </div>
</div>

<!-- Top Workers + Recent Bookings -->
<div class="admin-summary-row">
  <div class="card">
    <h3 style="margin-bottom:1rem;display:flex;align-items:center;gap:6px;"><?= svgIcon('trophy', 20) ?> Top Workers</h3>
    <div style="display:flex;flex-direction:column;gap:.875rem">
      <?php if (empty($topWorkers)): ?>
      <p style="font-size:.85rem;color:var(--text-muted);margin:0.5rem 0;">No completed jobs recorded yet.</p>
      <?php else: ?>
      <?php foreach ($topWorkers as $i => $w): ?>
      <div style="display:flex;align-items:center;gap:.875rem">
        <div style="width:26px;height:26px;border-radius:50%;background:var(--gradient-primary);display:flex;align-items:center;justify-content:center;font-size:.75rem;font-weight:700;color:#fff"><?= $i+1 ?></div>
        <div style="flex:1">
          <div style="font-size:.875rem;font-weight:600"><?= e($w['name']) ?></div>
          <div style="font-size:.75rem;color:var(--text-muted)"><?= number_format($w['total_jobs']) ?> completed jobs · ₱<?= number_format($w['completed_value'],0) ?> booking value</div>
        </div>
        <div style="font-size:.8rem;color:var(--color-warning);font-weight:600;display:inline-flex;align-items:center;gap:2px;"><?= svgIcon('star', 14) ?> <?= number_format($w['avg_rating'],1) ?></div>
      </div>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <a href="<?= BASE_URL ?>/admin/users.php?role=worker" class="btn btn-ghost btn-sm btn-full mt-3">View All Workers</a>
  </div>

  <div class="table-wrapper">
    <div class="table-header">
      <h3>Recent Bookings</h3>
      <a href="<?= BASE_URL ?>/admin/bookings.php" class="btn btn-ghost btn-sm">View All</a>
    </div>
    <table>
      <thead><tr><th>#</th><th>Service</th><th>Customer</th><th>Worker</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
        <?php foreach ($recentBookings as $b): ?>
        <tr>
          <td style="color:var(--text-muted);font-size:.8rem">#<?= $b['id'] ?></td>
          <td><span style="display:inline-flex;align-items:center;gap:4px;"><?= getCategoryIconSvg($b['icon'] ?? $b['service'], 16) ?> <?= e($b['service']) ?></span></td>
          <td style="font-size:.875rem"><?= e($b['customer']) ?></td>
          <td style="font-size:.875rem"><?= e($b['worker']) ?></td>
          <td><span data-status="<?= $b['status'] ?>"><?= ucwords(str_replace('_', ' ', $b['status'])) ?></span></td>
          <td style="font-size:.8rem;color:var(--text-muted)"><?= date('M d', strtotime($b['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="table-wrapper" style="margin-top:1.5rem">
  <div class="table-header">
    <h3 style="display:flex;align-items:center;gap:.4rem;">
      <?= svgIcon('shield', 18) ?> System Audit Log
    </h3>
    <span style="font-size:.8rem;color:var(--text-muted)">Latest recorded operational events</span>
  </div>
  <?php if (!$recentAdminActions): ?>
  <p style="padding:1.5rem;color:var(--text-muted);text-align:center;">No audit events recorded yet.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Event</th><th>Target Entity</th><th>Administrator</th><th>Operational Summary / Notes</th><th>Timestamp</th></tr></thead>
    <tbody>
      <?php foreach ($recentAdminActions as $action): 
        $details = getAuditActionDetails($action['action']);
      ?>
      <tr>
        <td>
          <span class="badge <?= $details['badge'] ?>" style="font-size:.75rem;font-weight:600;">
            <?= e($details['label']) ?>
          </span>
        </td>
        <td>
          <strong><?= e(ucfirst($action['target_type'])) ?></strong>
          <span style="color:var(--text-muted);font-size:.8rem;">#<?= (int)$action['target_id'] ?></span>
        </td>
        <td style="font-size:.875rem;"><?= e($action['admin_name']) ?></td>
        <td style="font-size:.8rem;color:var(--text-secondary);max-width:320px;line-height:1.4;">
          <?= e(formatAuditReason($action['reason'])) ?>
        </td>
        <td style="font-size:.8rem;color:var(--text-muted);white-space:nowrap;"><?= e(date('M d, Y H:i', strtotime($action['created_at']))) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// Booking trend chart
const isLightMode = document.documentElement.getAttribute('data-theme') === 'light';
const chartTextColor = isLightMode ? '#475569' : '#8B949E';
const chartGridColor = isLightMode ? 'rgba(0,0,0,.06)' : 'rgba(128,128,128,.1)';

const trendCtx = document.getElementById('trendChart').getContext('2d');
const trendGrad = trendCtx.createLinearGradient(0,0,0,240);
trendGrad.addColorStop(0,'rgba(234,88,12,.25)'); trendGrad.addColorStop(1,'rgba(234,88,12,0)');
new Chart(trendCtx,{type:'line',data:{
  labels:<?= json_encode($trendLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
  datasets:[{label:'Bookings',data:<?= json_encode($trendCounts) ?>,borderColor:'#EA580C',backgroundColor:trendGrad,borderWidth:2,fill:true,tension:.4,pointBackgroundColor:'#EA580C',pointRadius:4}]
},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:{grid:{color:chartGridColor},ticks:{color:chartTextColor}},y:{grid:{color:chartGridColor},ticks:{color:chartTextColor}}}}});

// Services doughnut
const svcCtx = document.getElementById('serviceChart').getContext('2d');
new Chart(svcCtx,{type:'doughnut',data:{
  labels:<?= json_encode(array_map(fn($s)=>$s['name'], $popularServices), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
  datasets:[{data:<?= json_encode(array_column($popularServices,'cnt')) ?>,backgroundColor:['#3B82F6','#10B981','#8B5CF6','#F59E0B','#EF4444','#06B6D4'],borderWidth:0,hoverOffset:6}]
},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{position:'bottom',labels:{color:chartTextColor,boxWidth:12,padding:10}}}}});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
