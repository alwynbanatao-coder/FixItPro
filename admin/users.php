<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();

$roleFilter = $_GET['role'] ?? '';
$search     = trim($_GET['q'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$page       = max(1,(int)($_GET['page']??1));
$limit      = ITEMS_PER_PAGE; $offset = ($page-1)*$limit;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verifyCsrf();
  $uid = (int)($_POST['id'] ?? 0);
  $action = $_POST['action'] ?? '';
  $targetStmt = $pdo->prepare('SELECT id,role,is_active,is_verified FROM users WHERE id=?');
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
    recordAdminAudit($pdo, (int)$_SESSION['user_id'], $action === 'archive' ? 'account.archived' : ($newActive ? 'account.restored' : 'account.suspended'), 'user', $uid, $action === 'archive' ? 'Account archived from user management.' : null, ['is_active'=>(int)$target['is_active'],'is_verified'=>(int)$target['is_verified']], ['is_active'=>$newActive,'is_verified'=>(int)$target['is_verified']]);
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

$stmt = $pdo->prepare("SELECT u.*, wp.id_document FROM users u LEFT JOIN worker_profiles wp ON u.id = wp.user_id $where ORDER BY u.created_at DESC LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$users = $stmt->fetchAll();

$pageTitle = 'User Management';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>User Management</h1><p>Manage customers and workers.</p></div>
</div>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>

<!-- Filters -->
<div class="card mb-3" style="padding:1rem 1.5rem">
  <form method="GET" style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
    <input type="text" name="q" class="form-control" placeholder="Search name or email…" value="<?= e($search) ?>" style="max-width:260px">
    <select name="role" class="form-control" style="max-width:160px" onchange="this.form.submit()">
      <option value="">All Roles</option>
      <option value="customer" <?= $roleFilter==='customer'?'selected':'' ?>>Customers</option>
      <option value="worker"   <?= $roleFilter==='worker'?'selected':'' ?>>Workers</option>
    </select>
    <select name="status" class="form-control" style="max-width:180px" aria-label="Filter by account status" onchange="this.form.submit()">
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
  <table class="table-adaptive-cards">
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
                    <a href="<?= BASE_URL ?>/api/serve_document.php?type=worker_id_doc&id=<?= (int)$u['id'] ?>" target="_blank" rel="noopener" style="font-size:0.75rem; color:var(--color-primary); font-weight:600; display:inline-flex; align-items:center; gap:0.25rem;"><?= svgIcon('document', 14) ?> View ID</a>
                  <?php else: ?>
                    <span style="font-size:0.75rem; color:var(--color-danger);">No ID</span>
                  <?php endif; ?>
                  <span style="color:var(--border);">·</span>
                  <a href="<?= BASE_URL ?>/admin/verifications.php?type=portfolio&q=<?= urlencode($u['name']) ?>" style="font-size:0.75rem; color:var(--text-secondary); font-weight:600; display:inline-flex; align-items:center; gap:0.25rem;"><?= svgIcon('image', 14) ?> View Portfolio</a>
                </div>
                <?php endif; ?>
            </div>
          </div>
        </td>
        <td data-label="Role"><span class="badge <?= $u['role']==='worker'?'badge-primary':'badge-neutral' ?>"><?= ucfirst($u['role']) ?></span></td>
        <td data-label="Phone" style="font-size:.875rem"><?= e($u['phone']??'—') ?></td>
        <td data-label="Verified"><?= $u['is_verified'] ? '<span class="badge badge-success" style="display:inline-flex;align-items:center;gap:.25rem;">' . svgIcon('checkmark', 14) . ' Verified</span>' : '<span class="badge badge-neutral">Pending</span>' ?></td>
        <td data-label="Status"><?= $u['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-danger">Suspended</span>' ?></td>
        <td data-label="Joined" style="font-size:.8rem;color:var(--text-muted)"><?= date('M d, Y', strtotime($u['created_at'])) ?></td>
        <td data-label="Actions">
          <div style="display:flex;gap:.5rem;flex-wrap:wrap">
            <form method="POST" style="display:inline-flex;gap:.35rem;flex-wrap:wrap">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
              <input type="hidden" name="action" value="set_active">
              <input type="hidden" name="is_active" value="<?= $u['is_active'] ? 0 : 1 ?>">
              <button type="submit" class="btn btn-sm btn-ghost" data-confirm="<?= $u['is_active'] ? 'Suspend' : 'Restore' ?> <?= e($u['name']) ?>'s account?">
                <?= $u['is_active']?'Suspend':'Restore' ?>
              </button>
              <?php if ($u['is_active']): ?>
              <button type="submit" name="action" value="archive" class="btn btn-sm btn-warning" data-confirm="Archive <?= e($u['name']) ?>'s account? They will no longer be active in the system.">Archive</button>
              <?php endif; ?>
            </form>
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
