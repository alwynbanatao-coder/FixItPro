<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();
$admin = getCurrentUser();

$currentType = $_GET['type'] ?? 'verification';
$allowedTypes = ['verification', 'certification', 'portfolio', 'all'];
if (!in_array($currentType, $allowedTypes, true)) {
    $currentType = 'verification';
}

$statusFilter = $_GET['status'] ?? 'pending';
$statusFilter = in_array($statusFilter, ['all', 'pending', 'approved', 'rejected', 'archived'], true) ? $statusFilter : 'pending';
$search = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = ITEMS_PER_PAGE;
$error = '';

// ── Handle Moderation Actions ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $type = $_POST['item_type'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $action = $_POST['moderation_action'] ?? '';
    $notes = trim($_POST['admin_notes'] ?? '');

    // 1. Portfolio Image Moderation
    if ($type === 'portfolio') {
        if (!in_array($action, ['approve', 'reject'], true) || !$id || ($action === 'reject' && $notes === '')) {
            $error = 'Invalid moderation request. Rejection notes are required.';
        } else {
            $newStatus = $action === 'approve' ? 'approved' : 'rejected';
            try {
                $pdo->beginTransaction();
                $targetStmt = $pdo->prepare('SELECT p.*, wp.user_id, u.name AS worker_name FROM portfolio_images p JOIN worker_profiles wp ON wp.id = p.worker_id JOIN users u ON u.id = wp.user_id WHERE p.id = ? FOR UPDATE');
                $targetStmt->execute([$id]);
                $target = $targetStmt->fetch();
                if (!$target || $target['status'] !== 'pending') {
                    throw new RuntimeException('This portfolio image is no longer pending and cannot be changed.');
                }

                $pdo->prepare('UPDATE portfolio_images SET status = ?, admin_notes = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?')
                    ->execute([$newStatus, $notes !== '' ? $notes : null, $admin['id'], $id]);

                recordAdminAudit(
                    $pdo,
                    (int)$admin['id'],
                    'portfolio.' . $newStatus,
                    'portfolio_image',
                    $id,
                    $notes !== '' ? $notes : null,
                    ['status' => $target['status'], 'admin_notes' => $target['admin_notes']],
                    ['status' => $newStatus, 'admin_notes' => $notes !== '' ? $notes : null]
                );

                if (!empty($target['user_id'])) {
                    $notifTitle = $newStatus === 'approved' ? 'Portfolio Image Approved' : 'Portfolio Image Not Approved';
                    $notifMsg = $newStatus === 'approved'
                        ? 'Your portfolio image has been approved and is now visible to customers on your public profile.'
                        : 'Your portfolio image submission was not approved.' . ($notes !== '' ? ' Reason: ' . $notes : ' Please submit a clearer photo of your work.');
                    $pdo->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'portfolio')")
                        ->execute([$target['user_id'], $notifTitle, $notifMsg]);
                }

                $pdo->commit();
                flash('success', 'Portfolio image ' . $newStatus . ' successfully.');
                redirect('/admin/verifications.php?' . http_build_query(['type' => 'portfolio', 'status' => $statusFilter, 'q' => $search, 'page' => $page]));
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $e->getMessage();
            }
        }
    }

    // 2. ID Document & Certification Moderation
    else {
        $table = $type === 'certification' ? 'worker_certifications' : ($type === 'verification' ? 'worker_verifications' : '');
        if (!$table || !in_array($action, ['approve','reject'], true) || !$id || ($action === 'reject' && $notes === '')) {
            $error = 'Invalid moderation request. Rejection notes are required.';
        } else {
            $newStatus = $action === 'approve' ? 'approved' : 'rejected';
            try {
                $pdo->beginTransaction();
                $targetStmt = $pdo->prepare("SELECT x.status, x.admin_notes, wp.user_id, u.is_verified FROM {$table} x JOIN worker_profiles wp ON wp.id=x.worker_id JOIN users u ON u.id=wp.user_id WHERE x.id=? FOR UPDATE");
                $targetStmt->execute([$id]);
                $target = $targetStmt->fetch();
                if (!$target || $target['status'] !== 'pending') {
                    throw new RuntimeException('This submission is no longer pending and cannot be changed.');
                }

                $stmt = $pdo->prepare("UPDATE {$table} SET status=?,admin_notes=?,reviewed_by=?,reviewed_at=NOW() WHERE id=? AND status='pending'");
                $stmt->execute([$newStatus, $notes !== '' ? $notes : null, $admin['id'], $id]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('This submission is no longer pending and cannot be changed.');
                }
                if ($type === 'verification') {
                    $verified = $action === 'approve' ? 1 : 0;
                    $pdo->prepare('UPDATE users SET is_verified=? WHERE id=?')->execute([$verified, $target['user_id']]);
                }
                recordAdminAudit(
                    $pdo,
                    (int)$admin['id'],
                    $type . '.' . $newStatus,
                    $type,
                    $id,
                    $action === 'reject' ? $notes : null,
                    ['status'=>$target['status'],'is_verified'=>(int)$target['is_verified'],'admin_notes'=>$target['admin_notes']],
                    ['status'=>$newStatus,'is_verified'=>$type === 'verification' ? ($action === 'approve' ? 1 : 0) : (int)$target['is_verified'],'admin_notes'=>$notes !== '' ? $notes : null]
                );
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $exception instanceof RuntimeException ? $exception->getMessage() : 'Unable to update this submission.';
            }

            if (!$error) {
                if ($target['user_id']) {
                    $notifTitle = $action === 'approve' ? 'Account Verified!' : 'Verification Update';
                    $notifMsg   = $action === 'approve'
                        ? 'Congratulations! Your account has been verified by an admin. You can now go online and start receiving bookings.'
                        : 'Your ' . $type . ' submission was not approved. Please review the admin notes and re-submit your documents, or contact support.';
                    $pdo->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'info')")
                        ->execute([$target['user_id'], $notifTitle, $notifMsg]);
                }

                flash('success', ucfirst($type) . ' ' . $newStatus . '.');
                redirect('/admin/verifications.php?' . http_build_query(['type' => $currentType, 'status' => $statusFilter, 'q' => $search, 'page' => $page]));
            }
        }
    }
}

// ── Tab Badge Counts ────────────────────────────────────────
$pendingVerifs = (int)$pdo->query("SELECT COUNT(*) FROM worker_verifications WHERE status='pending'")->fetchColumn();
$pendingCerts  = (int)$pdo->query("SELECT COUNT(*) FROM worker_certifications WHERE status='pending'")->fetchColumn();
$pendingPort   = (int)$pdo->query("SELECT COUNT(*) FROM portfolio_images WHERE status='pending'")->fetchColumn();

// ── Query Specific Tab Data ─────────────────────────────────
$items = [];
$totalCount = 0;
$totalPages = 1;

if ($currentType === 'portfolio') {
    $portWhere = [];
    $portParams = [];
    if ($statusFilter !== 'all') {
        $portWhere[] = 'p.status = ?';
        $portParams[] = $statusFilter;
    }
    if ($search !== '') {
        $portWhere[] = '(u.name LIKE ? OR u.email LIKE ? OR p.caption LIKE ?)';
        array_push($portParams, "%{$search}%", "%{$search}%", "%{$search}%");
    }
    $whereSql = $portWhere ? 'WHERE ' . implode(' AND ', $portWhere) : '';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM portfolio_images p JOIN worker_profiles wp ON wp.id = p.worker_id JOIN users u ON u.id = wp.user_id {$whereSql}");
    $countStmt->execute($portParams);
    $totalCount = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;

    $portStmt = $pdo->prepare("
        SELECT p.id, p.status, p.file_path, p.caption AS submission_name, p.created_at, p.reviewed_at, p.admin_notes,
               NULL AS issuing_body, u.name AS worker_name, u.email, 'portfolio' AS item_type
        FROM portfolio_images p
        JOIN worker_profiles wp ON wp.id = p.worker_id
        JOIN users u ON u.id = wp.user_id
        {$whereSql}
        ORDER BY (p.status = 'pending') DESC, p.created_at DESC
        LIMIT {$limit} OFFSET {$offset}
    ");
    $portStmt->execute($portParams);
    $items = $portStmt->fetchAll();
} else {
    $statusSql = $statusFilter === 'all' ? '' : ' AND x.status=?';
    $searchSql = $search === '' ? '' : ' AND (u.name LIKE ? OR u.email LIKE ? OR x.document_type LIKE ?)';
    $verificationParams = $statusFilter === 'all' ? [] : [$statusFilter];
    if ($search !== '') {
        array_push($verificationParams, "%{$search}%", "%{$search}%", "%{$search}%");
    }
    $certificationSearchSql = $search === '' ? '' : ' AND (u.name LIKE ? OR u.email LIKE ? OR x.cert_name LIKE ? OR x.issuing_body LIKE ?)';
    $certificationParams = $statusFilter === 'all' ? [] : [$statusFilter];
    if ($search !== '') {
        array_push($certificationParams, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%");
    }

    $queries = [];
    $allParams = [];
    if ($currentType === 'all' || $currentType === 'verification') {
        $queries[] = "
            SELECT x.id, x.status, x.file_path, x.created_at, x.reviewed_at, x.admin_notes,
                   x.document_type AS submission_name, NULL AS issuing_body,
                   u.name AS worker_name, u.email, 'verification' AS item_type
            FROM worker_verifications x
            JOIN worker_profiles wp ON wp.id=x.worker_id
            JOIN users u ON u.id=wp.user_id
            WHERE 1=1{$statusSql}{$searchSql}
        ";
        $allParams = array_merge($allParams, $verificationParams);
    }
    if ($currentType === 'all' || $currentType === 'certification') {
        $queries[] = "
            SELECT x.id, x.status, x.file_path, x.created_at, x.reviewed_at, x.admin_notes,
                   x.cert_name AS submission_name, x.issuing_body,
                   u.name AS worker_name, u.email, 'certification' AS item_type
            FROM worker_certifications x
            JOIN worker_profiles wp ON wp.id=x.worker_id
            JOIN users u ON u.id=wp.user_id
            WHERE 1=1{$statusSql}{$certificationSearchSql}
        ";
        $allParams = array_merge($allParams, $certificationParams);
    }

    $queueSql = implode(' UNION ALL ', $queries);
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM ({$queueSql}) queue_items");
    $countStmt->execute($allParams);
    $totalCount = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalCount / $limit));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $limit;
    $itemsStmt = $pdo->prepare("SELECT * FROM ({$queueSql}) queue_items ORDER BY (status='pending') DESC, created_at DESC LIMIT {$limit} OFFSET {$offset}");
    $itemsStmt->execute($allParams);
    $items = $itemsStmt->fetchAll();
}

function moderationBadge(string $status): string {
    $class = ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger'][$status] ?? 'badge-neutral';
    return '<span class="badge ' . $class . '">' . e(ucfirst($status)) . '</span>';
}

$pageTitle = 'Worker Verifications & Moderation';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1><?= svgIcon('shield', 28, 'icon-md') ?> Worker Verification & Moderation</h1>
    <p>Review worker identity documents, trade certifications, and uploaded work sample portfolios.</p>
  </div>
</div>

<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php $successFlash = getFlash('success'); if ($successFlash): ?><div class="alert alert-success" role="status"><?= e($successFlash) ?></div><?php endif; ?>

<!-- ── Navigation Tabs ──────────────────────────────────────── -->
<div class="tabs-nav" style="display:flex;gap:.5rem;margin-bottom:1.5rem;border-bottom:1px solid var(--border);padding-bottom:.5rem;flex-wrap:wrap;">
  <a href="?type=verification" class="btn btn-sm <?= $currentType === 'verification' ? 'btn-primary' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('shield', 16) ?> ID Verifications
    <?php if ($pendingVerifs > 0): ?>
      <span class="badge badge-danger" style="font-size:.7rem;padding:.15rem .45rem;border-radius:10px;"><?= $pendingVerifs ?></span>
    <?php endif; ?>
  </a>
  <a href="?type=certification" class="btn btn-sm <?= $currentType === 'certification' ? 'btn-primary' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('checkmark', 16) ?> Skill Certifications
    <?php if ($pendingCerts > 0): ?>
      <span class="badge badge-danger" style="font-size:.7rem;padding:.15rem .45rem;border-radius:10px;"><?= $pendingCerts ?></span>
    <?php endif; ?>
  </a>
  <a href="?type=portfolio" class="btn btn-sm <?= $currentType === 'portfolio' ? 'btn-primary' : 'btn-ghost' ?>" style="display:inline-flex;align-items:center;gap:.5rem;">
    <?= svgIcon('image', 16) ?> Portfolio Images
    <?php if ($pendingPort > 0): ?>
      <span class="badge badge-warning" style="font-size:.7rem;padding:.15rem .45rem;border-radius:10px;color:#000;"><?= $pendingPort ?></span>
    <?php endif; ?>
  </a>
</div>

<!-- Filter controls -->
<div class="card mb-3" style="padding:1rem 1.5rem">
  <form method="GET" style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="type" value="<?= e($currentType) ?>">
    <input type="search" name="q" class="form-control" placeholder="Search worker, document, or caption" value="<?= e($search) ?>" style="max-width:320px">
    <select name="status" class="form-control" style="max-width:180px" aria-label="Filter by submission status" onchange="this.form.submit()">
      <option value="pending" <?= $statusFilter==='pending'?'selected':'' ?>>Pending First</option>
      <option value="all" <?= $statusFilter==='all'?'selected':'' ?>>All Statuses</option>
      <option value="approved" <?= $statusFilter==='approved'?'selected':'' ?>>Approved</option>
      <option value="rejected" <?= $statusFilter==='rejected'?'selected':'' ?>>Rejected</option>
      <?php if ($currentType !== 'portfolio'): ?>
      <option value="archived" <?= $statusFilter==='archived'?'selected':'' ?>>Archived</option>
      <?php endif; ?>
    </select>
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <a href="<?= BASE_URL ?>/admin/verifications.php?type=<?= e($currentType) ?>" class="btn btn-ghost btn-sm">Clear</a>
    <span style="margin-left:auto;color:var(--text-muted);font-size:.875rem"><?= $totalCount ?> results</span>
  </form>
</div>

<!-- Table view -->
<div class="table-wrapper">
  <table>
    <thead>
      <tr>
        <th>Worker</th>
        <th>Type</th>
        <th><?= $currentType === 'portfolio' ? 'Preview & Caption' : 'Document / Certification' ?></th>
        <th>File</th>
        <th>Status</th>
        <th>Submitted</th>
        <th>Reviewed</th>
        <th>Notes</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $item): ?>
      <tr>
        <td>
          <strong><?= e($item['worker_name']) ?></strong>
          <small style="display:block;color:var(--text-muted)"><?= e($item['email']) ?></small>
        </td>
        <td>
          <span class="badge <?= $item['item_type'] === 'portfolio' ? 'badge-info' : 'badge-neutral' ?>">
            <?= e(ucfirst($item['item_type'])) ?>
          </span>
        </td>
        <td>
          <?php if ($item['item_type'] === 'portfolio'): ?>
            <div style="display:flex;align-items:center;gap:.75rem;">
              <a href="javascript:void(0)" onclick="viewImage('<?= BASE_URL ?>/api/serve_document.php?type=portfolio&amp;id=<?= (int)$item['id'] ?>', '<?= addslashes(e($item['submission_name'] ?: 'Work Sample')) ?>')" title="Click to preview full image">
                <img src="<?= BASE_URL ?>/api/serve_document.php?type=portfolio&amp;id=<?= (int)$item['id'] ?>" alt="Portfolio sample" style="width:64px;height:48px;object-fit:cover;border-radius:var(--radius-sm);border:1px solid var(--border);cursor:pointer;">
              </a>
              <span style="font-size:.85rem;font-weight:600;color:var(--text-primary);"><?= e($item['submission_name'] ?: 'Work Sample') ?></span>
            </div>
          <?php else: ?>
            <?= e($item['submission_name']) ?>
            <?php if ($item['item_type']==='certification' && $item['issuing_body']): ?>
              <small style="display:block;color:var(--text-muted)"><?= e($item['issuing_body']) ?></small>
            <?php endif; ?>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($item['item_type'] === 'portfolio'): ?>
            <a href="javascript:void(0)" onclick="viewImage('<?= BASE_URL ?>/api/serve_document.php?type=portfolio&amp;id=<?= (int)$item['id'] ?>', '<?= addslashes(e($item['submission_name'] ?: 'Work Sample')) ?>')" style="display:inline-flex;align-items:center;gap:4px;font-size:.8rem;cursor:pointer;">
              <?= svgIcon('image', 14) ?> Quick preview
            </a>
          <?php else: ?>
            <a href="<?= BASE_URL ?>/api/serve_document.php?type=<?= urlencode($item['item_type']) ?>&id=<?= (int)$item['id'] ?>" target="_blank" rel="noopener" style="display:inline-flex;align-items:center;gap:4px;font-size:.8rem;">
              <?= svgIcon('document', 14) ?> View file
            </a>
          <?php endif; ?>
        </td>
        <td><?= moderationBadge($item['status']) ?></td>
        <td style="font-size:.8rem;color:var(--text-muted)"><?= e(date('M d, Y H:i', strtotime($item['created_at']))) ?></td>
        <td style="font-size:.8rem;color:var(--text-muted)"><?= $item['reviewed_at'] ? e(date('M d, Y H:i', strtotime($item['reviewed_at']))) : '—' ?></td>
        <td style="font-size:.8rem;max-width:200px;"><?= $item['status']==='rejected' ? e($item['admin_notes'] ?: '—') : '—' ?></td>
        <td>
          <?php if ($item['status']==='pending'): ?>
          <div style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:flex-start">
            <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="item_type" value="<?= e($item['item_type']) ?>">
              <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
              <input type="hidden" name="moderation_action" value="approve">
              <button class="btn btn-secondary btn-sm" type="submit">Approve</button>
            </form>
            <form method="POST" style="display:flex;gap:.35rem;flex-wrap:wrap;align-items:flex-start">
              <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
              <input type="hidden" name="item_type" value="<?= e($item['item_type']) ?>">
              <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
              <input type="hidden" name="moderation_action" value="reject">
              <textarea name="admin_notes" class="form-control" rows="2" required aria-label="Rejection reason" placeholder="Rejection reason" style="min-width:160px;max-width:220px;font-size:.8rem;"></textarea>
              <button class="btn btn-danger btn-sm" type="submit" data-confirm-danger="This will reject <?= e($item['worker_name']) ?>'s <?= e($item['item_type']) ?> submission. This cannot be undone." data-confirm-word="REJECT">Reject</button>
            </form>
          </div>
          <?php else: ?>—<?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$items): ?>
        <tr><td colspan="9" style="text-align:center;padding:3rem;color:var(--text-muted)">No submissions found in this queue.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php if ($totalPages > 1): ?>
<div style="display:flex;gap:.5rem;justify-content:center;margin-top:1.5rem;flex-wrap:wrap">
  <?php for ($pageNumber=1; $pageNumber<=$totalPages; $pageNumber++): ?>
  <a href="?<?= e(http_build_query(['type'=>$currentType, 'page'=>$pageNumber, 'status'=>$statusFilter, 'q'=>$search])) ?>" class="btn btn-sm <?= $pageNumber===$page?'btn-primary':'btn-ghost' ?>" aria-current="<?= $pageNumber===$page?'page':'false' ?>"><?= $pageNumber ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
