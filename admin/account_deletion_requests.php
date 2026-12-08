<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';
requireLogin(ROLE_ADMIN);
$pdo = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $requestId = (int)($_POST['request_id'] ?? 0);
    $status = (string)($_POST['status'] ?? '');
    $note = trim((string)($_POST['resolution_note'] ?? ''));
    if ($requestId <= 0 || !in_array($status, ['handled', 'declined'], true) || $note === '') {
        http_response_code(400);
        exit('A request, valid outcome, and resolution note are required.');
    }

    $pdo->beginTransaction();
    try {
        $requestStmt = $pdo->prepare("
            SELECT r.*, u.name, u.email, u.role
            FROM account_deletion_requests r
            JOIN users u ON u.id=r.user_id
            WHERE r.id=?
            FOR UPDATE
        ");
        $requestStmt->execute([$requestId]);
        $request = $requestStmt->fetch(PDO::FETCH_ASSOC);
        if (!$request || $request['status'] !== 'pending') {
            throw new RuntimeException('This request has already been resolved or no longer exists.');
        }

        $pdo->prepare("
            UPDATE account_deletion_requests
            SET status=?, resolved_by=?, resolved_at=NOW(), resolution_note=?
            WHERE id=? AND status='pending'
        ")->execute([$status, (int)$_SESSION['user_id'], $note, $requestId]);

        recordAdminAudit(
            $pdo,
            (int)$_SESSION['user_id'],
            'account_deletion.' . $status,
            'account_deletion_request',
            $requestId,
            $note,
            ['status' => 'pending', 'user_id' => (int)$request['user_id']],
            ['status' => $status, 'user_id' => (int)$request['user_id'], 'resolution_note' => $note]
        );
        $pdo->commit();
        flash('success', 'Account deletion request marked ' . $status . '.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Account deletion request resolution failed: ' . $exception->getMessage());
        flash('error', $exception instanceof RuntimeException
            ? $exception->getMessage()
            : 'Could not resolve the account deletion request.');
    }

    redirect('/admin/account_deletion_requests.php');
}

$statusFilter = (string)($_GET['status'] ?? 'pending');
if (!in_array($statusFilter, ['pending', 'handled', 'declined', 'all'], true)) {
    $statusFilter = 'pending';
}
$where = $statusFilter === 'all' ? '' : 'WHERE r.status=?';
$stmt = $pdo->prepare("
    SELECT r.id, r.user_id, r.requested_at, r.status, r.resolved_at,
           r.resolution_note, requester.name, requester.email, requester.role,
           resolver.name AS resolver_name
    FROM account_deletion_requests r
    JOIN users requester ON requester.id=r.user_id
    LEFT JOIN users resolver ON resolver.id=r.resolved_by
    $where
    ORDER BY (r.status='pending') DESC, r.requested_at DESC
");
$stmt->execute($statusFilter === 'all' ? [] : [$statusFilter]);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Account Deletion Requests';
include __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/admin_section_nav.php';
?>

<div class="page-header">
  <div><h1>Account Deletion Requests</h1><p>Review and record an outcome for customer and worker requests.</p></div>
</div>
<?php adminSectionNav('accounts'); ?>
<?php $success = getFlash('success'); if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<?php $error = getFlash('error'); if ($error): ?><div class="alert alert-danger" role="alert" aria-live="polite"><?= e($error) ?></div><?php endif; ?>

<div class="card mb-3">
  <p><strong>Important:</strong> resolving a request does not delete the account. Follow the documented anonymize-not-delete procedure and retain booking, complaint, billing, and audit history where required.</p>
  <form method="GET" style="display:flex;gap:.75rem;align-items:center">
    <label for="request-status">Status</label>
    <select id="request-status" name="status" class="form-control" style="max-width:220px">
      <?php foreach (['pending' => 'Pending', 'handled' => 'Handled', 'declined' => 'Declined', 'all' => 'All'] as $value => $label): ?>
        <option value="<?= e($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-primary btn-sm" type="submit">Filter</button>
  </form>
</div>

<?php if (!$requests): ?>
  <div class="empty-state card"><h3>No requests found</h3></div>
<?php else: ?>
  <div class="table-wrapper">
    <table class="table-adaptive-cards">
      <thead><tr><th>Request</th><th>Account</th><th>Requested</th><th>Status / Notes</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($requests as $request): ?>
        <tr>
          <td data-label="Request">#<?= (int)$request['id'] ?></td>
          <td data-label="Account">
            <strong><?= e($request['name']) ?></strong><br>
            <span><?= e($request['email']) ?></span><br>
            <span class="badge badge-neutral"><?= e(ucfirst($request['role'])) ?></span>
            <small style="display:block">User #<?= (int)$request['user_id'] ?></small>
          </td>
          <td data-label="Requested"><?= e(date('M d, Y g:i A', strtotime($request['requested_at']))) ?></td>
          <td data-label="Status / Notes">
            <span class="badge <?= $request['status'] === 'pending' ? 'badge-warning' : ($request['status'] === 'handled' ? 'badge-success' : 'badge-neutral') ?>"><?= e(ucfirst($request['status'])) ?></span>
            <?php if ($request['resolution_note']): ?>
              <p><?= nl2br(e($request['resolution_note'])) ?></p>
              <small><?= e($request['resolver_name'] ?: 'Former administrator') ?> · <?= e($request['resolved_at'] ?: '') ?></small>
            <?php endif; ?>
          </td>
          <td data-label="Action">
            <?php if ($request['status'] === 'pending'): ?>
              <form method="POST" style="min-width:240px">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
                <label for="request-resolution-note-<?= (int)$request['id'] ?>">Resolution notes</label>
                <textarea id="request-resolution-note-<?= (int)$request['id'] ?>" class="form-control" name="resolution_note" required maxlength="5000" rows="3" placeholder="Record the review outcome and any anonymization action taken."></textarea>
                <div style="display:flex;gap:.5rem;margin-top:.5rem">
                  <button type="submit" class="btn btn-primary btn-sm" name="status" value="handled" data-confirm="Mark this request handled? This does not delete the account.">Mark handled</button>
                  <button type="submit" class="btn btn-ghost btn-sm" name="status" value="declined" data-confirm="Decline this account deletion request?">Decline</button>
                </div>
              </form>
            <?php else: ?>
              <span>Resolved<?= $request['resolved_at'] ? ' ' . e(date('M d, Y g:i A', strtotime($request['resolved_at']))) : '' ?></span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
