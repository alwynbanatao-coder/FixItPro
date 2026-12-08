<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/admin_enforcement.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();

$roleFilter = $_GET['role'] ?? '';
$search     = trim($_GET['q'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$page       = max(1,(int)($_GET['page']??1));
$limit      = min(10, ITEMS_PER_PAGE); $offset = ($page-1)*$limit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verifyCsrf();
  $uid = (int)($_POST['id'] ?? 0);
  $action = (string)($_POST['action'] ?? '');

  if (in_array($action, ['issue_warning', 'restrict_customer', 'lift_restriction', 'force_worker_offline'], true)) {
    $reason = trim((string)($_POST['enforcement_reason'] ?? ''));
    try {
      if ($action === 'issue_warning') {
        $res = adminIssueFormalWarning($pdo, (int)$_SESSION['user_id'], $uid, $reason);
        flash('success', "Formal warning sent to {$res['name']}.");
      } elseif ($action === 'restrict_customer') {
        $days = (int)($_POST['restriction_days'] ?? 7);
        $res = adminRestrictCustomerBooking($pdo, (int)$_SESSION['user_id'], $uid, $days, $reason);
        flash('success', "Customer {$res['name']} restricted from new bookings for {$res['days']} days.");
      } elseif ($action === 'lift_restriction') {
        $res = adminLiftCustomerBookingRestriction($pdo, (int)$_SESSION['user_id'], $uid, $reason);
        flash('success', "Booking restriction lifted for {$res['name']}.");
      } elseif ($action === 'force_worker_offline') {
        $res = adminForceWorkerOffline($pdo, (int)$_SESSION['user_id'], $uid, $reason);
        flash('success', "Worker {$res['name']} has been set offline.");
      }
    } catch (Throwable $e) {
      flash('error', ($e instanceof DomainException || $e instanceof InvalidArgumentException) ? $e->getMessage() : 'Unable to apply this account action.');
    }
    redirect('/admin/users.php?' . http_build_query(['role'=>$roleFilter, 'status'=>$statusFilter, 'q'=>$search, 'page'=>$page]));
  }

  $targetStmt = $pdo->prepare('SELECT id,name,role,is_active,is_verified FROM users WHERE id=?');
  $targetStmt->execute([$uid]);
  $target = $targetStmt->fetch();
  $newActive = $action === 'archive' ? 0 : filter_var($_POST['is_active'] ?? null, FILTER_VALIDATE_INT);
  if (!$target || $target['role'] === 'admin' || !in_array($action, ['set_active','archive'], true) || !in_array($newActive, [0,1], true)) {
    http_response_code(400);
    exit('Invalid account status action.');
  }
  $pdo->beginTransaction();
  try {
    $pdo->prepare('UPDATE users SET is_active=? WHERE id=? AND role != "admin"')->execute([$newActive, $uid]);
    if ($newActive === 0 && $target['role'] === 'worker') {
      $pdo->prepare('UPDATE worker_profiles SET is_available=0 WHERE user_id=?')->execute([$uid]);
    }
    $note = trim((string)($_POST['enforcement_reason'] ?? ''));
    $auditNote = $note !== '' ? $note : ($action === 'archive' ? 'Account archived from user management.' : null);
    recordAdminAudit($pdo, (int)$_SESSION['user_id'], $action === 'archive' ? 'account.archived' : ($newActive ? 'account.restored' : 'account.suspended'), 'user', $uid, $auditNote, ['is_active'=>(int)$target['is_active'],'is_verified'=>(int)$target['is_verified']], ['is_active'=>$newActive,'is_verified'=>(int)$target['is_verified']]);
    adminEnforcementNotify(
      $pdo,
      $uid,
      $newActive ? 'Account access restored' : 'Account suspended by administrator',
      $newActive ? 'Your FixItPro account access has been restored by an administrator.' : ('Your FixItPro account has been suspended by an administrator.' . ($note !== '' ? " Reason: {$note}" : '')),
      'system',
      null
    );
    $pdo->commit();
  } catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $exception;
  }
  flash('success', 'Account status updated.');
  redirect('/admin/users.php?' . http_build_query(['role'=>$roleFilter, 'status'=>$statusFilter, 'q'=>$search, 'page'=>$page]));
}

// Build query
$where = 'WHERE u.role != "admin"';
$params = [];
if (in_array($roleFilter, ['customer','worker'], true)) { $where .= ' AND u.role=?'; $params[] = $roleFilter; }
if ($statusFilter === 'active') { $where .= ' AND u.is_active=1'; }
elseif ($statusFilter === 'suspended') { $where .= ' AND u.is_active=0'; }
elseif ($statusFilter === 'unverified') { $where .= ' AND u.role="worker" AND u.is_verified=0'; }
if ($search)     { $where .= ' AND (u.name LIKE ? OR u.email LIKE ?)'; $params[] = "%$search%"; $params[] = "%$search%"; }

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u $where");
$countStmt->execute($params);
$totalCount = (int)$countStmt->fetchColumn();
$totalPages = ceil($totalCount / $limit);

$stmt = $pdo->prepare("SELECT u.*, wp.id_document, wp.is_available AS worker_is_available,
    (SELECT COUNT(*) FROM complaints c WHERE c.against_id = u.id AND c.status IN ('open','under_review')) AS open_complaints
    FROM users u LEFT JOIN worker_profiles wp ON u.id = wp.user_id $where ORDER BY u.created_at DESC LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$users = $stmt->fetchAll();
$peopleSummary = $pdo->query("SELECT COUNT(*) AS total, SUM(role='customer') AS customers, SUM(role='worker') AS workers, SUM(is_active=0) AS inactive FROM users WHERE role IN ('customer','worker')")->fetch(PDO::FETCH_ASSOC);

$pageTitle = 'User Management';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>People</h1><p>Inspect customer and worker accounts, verification, and status.</p></div>
</div>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>
<?php $errorFlash = getFlash('error'); if ($errorFlash): ?><div class="alert alert-danger" role="alert"><?= e($errorFlash) ?></div><?php endif; ?>

<div class="admin-metric-strip" aria-label="People summary">
  <a data-async-tab class="admin-metric" href="?role="><span>Accounts</span><strong><?= number_format((int)$peopleSummary['total']) ?></strong></a>
  <a data-async-tab class="admin-metric" href="?role=customer"><span>Customers</span><strong><?= number_format((int)$peopleSummary['customers']) ?></strong></a>
  <a data-async-tab class="admin-metric" href="?role=worker"><span>Workers</span><strong><?= number_format((int)$peopleSummary['workers']) ?></strong></a>
  <a data-async-tab class="admin-metric" href="?status=suspended"><span>Inactive accounts</span><strong><?= number_format((int)$peopleSummary['inactive']) ?></strong></a>
</div>
<nav class="admin-section-nav" role="tablist" aria-label="People related workflows"><a data-async-tab role="tab" aria-selected="true" class="admin-section-link is-active" aria-current="page" href="<?= BASE_URL ?>/admin/users.php">Accounts</a><a data-async-tab role="tab" aria-selected="false" class="admin-section-link" href="<?= BASE_URL ?>/admin/verifications.php">Worker verification</a><a data-async-tab role="tab" aria-selected="false" class="admin-section-link" href="<?= BASE_URL ?>/admin/portfolio.php">Portfolio moderation</a><a data-async-tab role="tab" aria-selected="false" class="admin-section-link" href="<?= BASE_URL ?>/admin/account_deletion_requests.php">Deletion requests</a></nav>

<!-- Filters -->
<div class="card mb-3" style="padding:1rem 1.5rem">
  <form method="GET" style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
    <label class="sr-only" for="admin-user-search">Search name or email</label>
    <input id="admin-user-search" type="text" name="q" class="form-control" placeholder="Search name or email…" value="<?= e($search) ?>" style="max-width:260px">
    <label class="sr-only" for="admin-user-role">Filter by role</label>
    <select id="admin-user-role" name="role" class="form-control" style="max-width:160px" onchange="this.form.submit()">
      <option value="">All Roles</option>
      <option value="customer" <?= $roleFilter==='customer'?'selected':'' ?>>Customers</option>
      <option value="worker"   <?= $roleFilter==='worker'?'selected':'' ?>>Workers</option>
    </select>
    <label class="sr-only" for="admin-user-status">Filter by account status</label>
    <select id="admin-user-status" name="status" class="form-control" style="max-width:180px" onchange="this.form.submit()">
      <option value="">All Statuses</option>
      <option value="active" <?= $statusFilter==='active'?'selected':'' ?>>Active</option>
      <option value="suspended" <?= $statusFilter==='suspended'?'selected':'' ?>>Suspended</option>
      <option value="unverified" <?= $statusFilter==='unverified'?'selected':'' ?>>Workers to verify</option>
    </select>
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <a href="<?= BASE_URL ?>/admin/users.php" class="btn btn-ghost btn-sm">Clear</a>
    <span style="margin-left:auto;color:var(--text-muted);font-size:.875rem"><?= $totalCount ?> results</span>
  </form>
</div>

<div class="table-wrapper">
  <table class="table-adaptive-cards admin-people-table">
    <thead><tr><th>User</th><th>Role</th><th>Phone</th><th>Verified</th><th>Status</th><th>Joined</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach ($users as $u): ?>
      <tr>
        <td data-label="User">
          <div class="td-user">
            <div class="td-avatar"><?= strtoupper(substr($u['name'],0,1)) ?></div>
            <div>
                <div class="td-name"><?= e($u['name']) ?></div>
                <div class="td-email"><?= e($u['email']) ?></div>
                <?php if ($u['role'] === 'worker'): ?>
                <div style="margin-top:4px; display:flex; gap:0.4rem; flex-wrap:wrap; align-items:center;">
                  <?php if (!empty($u['id_document'])): ?>
                    <a href="<?= BASE_URL ?>/api/serve_document.php?type=worker_id_doc&id=<?= (int)$u['id'] ?>" target="_blank" rel="noopener" class="admin-status-orange" style="font-size:0.75rem; font-weight:600; display:inline-flex; align-items:center; gap:0.25rem;"><?= svgIcon('document', 14) ?> View ID</a>
                  <?php else: ?>
                    <span class="admin-status-danger" style="font-size:0.75rem;">No ID</span>
                  <?php endif; ?>
                  <span style="color:var(--border);">·</span>
                  <a href="<?= BASE_URL ?>/admin/portfolio.php?q=<?= urlencode($u['name']) ?>" style="font-size:0.75rem; color:var(--text-secondary); font-weight:600; display:inline-flex; align-items:center; gap:0.25rem;"><?= svgIcon('image', 14) ?> View Portfolio</a>
                </div>
                <?php endif; ?>
            </div>
          </div>
        </td>
        <td data-label="Role"><span class="badge <?= $u['role']==='worker'?'badge-primary':'badge-neutral' ?>"><?= ucfirst($u['role']) ?></span></td>
        <td data-label="Phone" style="font-size:.875rem"><?= e($u['phone']??'—') ?></td>
        <td data-label="Verified"><?= $u['is_verified'] ? '<span class="badge badge-success" style="display:inline-flex;align-items:center;gap:.25rem;">' . svgIcon('checkmark', 14) . ' Verified</span>' : '<span class="badge badge-neutral">Pending</span>' ?></td>
        <?php
          $isRestricted = ($u['role'] === 'customer') && !empty($u['booking_restricted_until']) && strtotime((string)$u['booking_restricted_until']) > time();
          $isWorkerOnline = ($u['role'] === 'worker') && (int)($u['worker_is_available'] ?? 0) === 1;
          $openComplaints = (int)($u['open_complaints'] ?? 0);
        ?>
        <td data-label="Status">
          <div style="display:flex;flex-direction:column;align-items:flex-start;gap:.3rem;">
            <?= $u['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-danger">Suspended</span>' ?>
            <?php if ($isRestricted): ?>
              <span class="badge badge-warning tabular-nums">Restricted until <?= date('M d, Y', strtotime((string)$u['booking_restricted_until'])) ?></span>
            <?php endif; ?>
            <?php if ($u['role'] === 'worker'): ?>
              <span class="badge <?= $isWorkerOnline ? 'badge-info' : 'badge-neutral' ?>"><?= $isWorkerOnline ? 'Online' : 'Offline' ?></span>
            <?php endif; ?>
            <?php if ($openComplaints > 0): ?>
              <a href="<?= BASE_URL ?>/admin/complaints.php?tab=complaints&amp;q=<?= urlencode($u['name']) ?>" class="badge badge-danger tabular-nums" style="text-decoration:none;"><?= $openComplaints ?> open <?= $openComplaints === 1 ? 'complaint' : 'complaints' ?></a>
            <?php endif; ?>
          </div>
        </td>
        <td data-label="Joined" style="font-size:0.875rem;color:var(--text-muted)"><?= date('M d, Y', strtotime($u['created_at'])) ?></td>
        <td data-label="Actions">
          <div style="display:flex;flex-direction:column;gap:.45rem;">
            <form method="POST" style="display:inline-flex;gap:.35rem;flex-wrap:wrap">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
              <input type="hidden" name="action" value="set_active">
              <input type="hidden" name="is_active" value="<?= $u['is_active'] ? 0 : 1 ?>">
              <button type="submit" class="btn btn-sm <?= $u['is_active'] ? 'btn-danger' : 'btn-primary' ?>" data-confirm="<?= $u['is_active'] ? 'Suspend' : 'Restore' ?> <?= e($u['name']) ?>'s account?">
                <?= $u['is_active']?'Suspend':'Restore' ?>
              </button>
              <?php if ($u['is_active']): ?>
              <button type="submit" name="action" value="archive" class="btn btn-sm btn-ghost" data-confirm="Archive <?= e($u['name']) ?>'s account? They will no longer be active in the system.">Archive</button>
              <?php endif; ?>
            </form>
            <details class="p6-disclosure">
              <summary style="font-size:.78rem;min-height:32px;">Enforcement controls</summary>
              <div style="display:grid;gap:.55rem;margin-top:.4rem;min-width:13rem;">
                <form method="POST" class="admin-case-form">
                  <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                  <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                  <input type="hidden" name="action" value="issue_warning">
                  <input type="text" name="enforcement_reason" class="form-control" minlength="5" maxlength="500" required placeholder="Formal warning message...">
                  <button type="submit" class="btn btn-outline btn-sm" data-confirm="Send formal warning to <?= e($u['name']) ?>?">Issue Warning</button>
                </form>
                <?php if ($u['role'] === 'customer'): ?>
                  <?php if ($isRestricted): ?>
                  <form method="POST" class="admin-case-form">
                    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                    <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                    <input type="hidden" name="action" value="lift_restriction">
                    <button type="submit" class="btn btn-ghost btn-sm" data-confirm="Lift booking restriction for <?= e($u['name']) ?>?">Lift Restriction</button>
                  </form>
                  <?php else: ?>
                  <form method="POST" class="admin-case-form">
                    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                    <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                    <input type="hidden" name="action" value="restrict_customer">
                    <select name="restriction_days" class="form-select" required><option value="7">Restrict 7 days</option><option value="14">Restrict 14 days</option><option value="30">Restrict 30 days</option></select>
                    <input type="text" name="enforcement_reason" class="form-control" minlength="5" maxlength="500" required placeholder="Restriction rationale...">
                    <button type="submit" class="btn btn-danger btn-sm" data-confirm="Restrict new bookings for <?= e($u['name']) ?>?">Restrict Customer</button>
                  </form>
                  <?php endif; ?>
                <?php elseif ($isWorkerOnline): ?>
                  <form method="POST" class="admin-case-form">
                    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                    <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                    <input type="hidden" name="action" value="force_worker_offline">
                    <input type="text" name="enforcement_reason" class="form-control" minlength="5" maxlength="500" required placeholder="Reason for setting offline...">
                    <button type="submit" class="btn btn-danger btn-sm" data-confirm="Force <?= e($u['name']) ?> offline now?">Force Worker Offline</button>
                  </form>
                <?php endif; ?>
              </div>
            </details>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-top:1.5rem">
  <?php for ($i=1;$i<=$totalPages;$i++): ?>
  <a href="?<?= e(http_build_query(['page'=>$i,'role'=>$roleFilter,'status'=>$statusFilter,'q'=>$search])) ?>"
     class="btn btn-sm <?= $i===$page?'btn-primary':'btn-ghost' ?>"><?= $i ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
