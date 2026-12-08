<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();
$stats = $pdo->query("SELECT COUNT(*) AS total,
  SUM(status='completed') AS completed,
  SUM(status IN ('pending','quotation_pending')) AS pending,
  SUM(status IN ('arrived','in_progress')) AS active
  FROM bookings")->fetch(PDO::FETCH_ASSOC);
$monthly = $pdo->query("SELECT DATE_FORMAT(created_at,'%Y-%m') AS month, COUNT(*) AS total,
  SUM(status='completed') AS completed FROM bookings
  WHERE created_at>=DATE_SUB(DATE_FORMAT(CURDATE(),'%Y-%m-01'),INTERVAL 5 MONTH)
  GROUP BY DATE_FORMAT(created_at,'%Y-%m') ORDER BY month")->fetchAll(PDO::FETCH_ASSOC);
$monthRows = [];
foreach ($monthly as $m) $monthRows[$m['month']] = $m;
$months = [];
for ($i=5;$i>=0;$i--) {
  $key = date('Y-m', strtotime('-'.$i.' months', strtotime(date('Y-m-01'))));
  $months[] = ['label'=>date('M Y',strtotime($key.'-01')), 'total'=>(int)($monthRows[$key]['total']??0), 'completed'=>(int)($monthRows[$key]['completed']??0)];
}
$maxMonth = max(1, ...array_column($months,'total'));
$services = $pdo->query("SELECT name, COUNT(*) AS total FROM (
    SELECT c.name FROM bookings b JOIN categories c ON c.id=b.category_id
      WHERE b.status='completed' AND b.booking_model='legacy_hourly'
    UNION ALL
    SELECT bqs.service_name_snapshot AS name FROM bookings b
      JOIN booking_quotation_services bqs ON bqs.quotation_id=b.accepted_quotation_id
      WHERE b.status='completed' AND b.booking_model='specific_quote'
  ) completed_services GROUP BY name ORDER BY total DESC,name LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
$audit = $pdo->query("SELECT a.action,a.target_type,a.target_id,a.reason,a.created_at,u.name AS admin_name
  FROM admin_audit_log a JOIN users u ON u.id=a.admin_id ORDER BY a.created_at DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
$pageTitle = 'Reports & Audit';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div><h1>Reports &amp; Audit</h1><p>Operational booking activity and recorded administrator decisions.</p></div></div>
<div class="admin-workspace">
  <div class="admin-metric-strip">
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php"><span>Total bookings</span><strong><?= number_format((int)$stats['total']) ?></strong></a>
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php?status=completed"><span>Completed jobs</span><strong><?= number_format((int)$stats['completed']) ?></strong></a>
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php?status=pending"><span>Pending bookings</span><strong><?= number_format((int)$stats['pending']) ?></strong></a>
    <a class="admin-metric" href="<?= BASE_URL ?>/admin/bookings.php?status=in_progress"><span>Active jobs</span><strong><?= number_format((int)$stats['active']) ?></strong></a>
  </div>
  <div class="admin-report-grid">
    <section class="admin-panel"><h2>Bookings by month</h2><p class="admin-report-caption">Created bookings in the current and previous five months.</p>
      <div class="admin-bars" role="img" aria-label="Monthly booking counts">
      <?php foreach ($months as $m): ?><div class="admin-bar-row"><span><?= e($m['label']) ?></span><div class="admin-bar-track"><span style="width:<?= round($m['total']/$maxMonth*100) ?>%"></span></div><strong><?= $m['total'] ?></strong></div><?php endforeach; ?>
      </div>
    </section>
    <section class="admin-panel"><h2>Completed services</h2><p class="admin-report-caption">Recorded service distribution across completed bookings.</p>
      <?php if (!$services): ?><p class="admin-empty">No completed services recorded.</p><?php else: ?><div class="admin-service-list"><?php foreach ($services as $s): ?><div><span><?= e($s['name']) ?></span><strong><?= number_format((int)$s['total']) ?></strong></div><?php endforeach; ?></div><?php endif; ?>
    </section>
  </div>
  <section class="admin-panel"><div class="admin-workspace-head"><div><h2>System audit</h2><p>Recent administrator actions, with recorded target and rationale.</p></div></div>
    <div class="admin-table-scroll"><table class="table"><thead><tr><th>When</th><th>Administrator</th><th>Action</th><th>Target</th><th>Reason</th></tr></thead><tbody>
      <?php if (!$audit): ?><tr><td colspan="5" class="admin-empty">No administrator actions recorded.</td></tr><?php endif; ?>
      <?php foreach ($audit as $item): ?><tr><td><?= e(date('M j, Y g:i A',strtotime($item['created_at']))) ?></td><td><?= e($item['admin_name']) ?></td><td><code><?= e($item['action']) ?></code></td><td><?= e($item['target_type']) ?> #<?= (int)$item['target_id'] ?></td><td><?= e((string)$item['reason']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </section>
  <p class="admin-report-caption">Worker discovery continues to use the established DSS rating, proximity, and availability weights. These reports do not change ranking or booking decisions.</p>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
