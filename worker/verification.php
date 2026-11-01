<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();
if (!$wp) { http_response_code(503); exit('Your worker profile is unavailable. Please contact support.'); }
$categories = $pdo->query('SELECT id,name FROM categories WHERE is_active=1 ORDER BY name')->fetchAll();
$error = '';
$success = '';

require_once __DIR__ . '/../includes/worker_profile_workflows.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $action = profileText($_POST, 'upload_type', 20, true);
        if (!in_array($action, ['verification','certification'], true)) throw new DomainException('Invalid upload request.');
        $file = $_FILES[$action === 'verification' ? 'document' : 'certificate'] ?? [];
        submitWorkerDocument($pdo, (int)$user['id'], $action, $_POST, $file);
        flash('success', ucfirst($action) . ' received. Check its review status below.');
        redirect('/worker/verification.php');
    } catch (Throwable $e) {
        $error = $e instanceof DomainException || $e instanceof InvalidArgumentException
            || ($e instanceof RuntimeException && !$e instanceof PDOException)
            ? $e->getMessage() : 'Could not save your submission. Please try again.';
        if ($e instanceof PDOException) error_log('Worker document transaction failed.');
    }
}

$verificationStmt = $pdo->prepare('SELECT * FROM worker_verifications WHERE worker_id=? ORDER BY created_at DESC');
$verificationStmt->execute([$wp['id']]);
$verifications = $verificationStmt->fetchAll();
$certificationStmt = $pdo->prepare('SELECT wc.*, c.name AS category_name FROM worker_certifications wc LEFT JOIN categories c ON c.id=wc.category_id WHERE wc.worker_id=? ORDER BY wc.created_at DESC');
$certificationStmt->execute([$wp['id']]);
$certifications = $certificationStmt->fetchAll();

function submissionBadge(string $status): string {
    $class = ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger'][$status] ?? 'badge-neutral';
    return '<span class="badge ' . $class . '">' . e(ucfirst($status)) . '</span>';
}

$pageTitle = 'Verification & Certifications';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div><h1>Verification & Certifications</h1><p>Submit documents to build customer confidence.</p></div></div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<style>
.verification-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1.5rem;
}
.verification-grid .card {
  min-width: 0;
  overflow-wrap: anywhere;
  word-break: break-word;
}
@media (max-width: 768px) {
  .verification-grid {
    grid-template-columns: 1fr;
    gap: 1rem;
  }
}
</style>

<div class="verification-grid">
  <div class="card">
    <h3 style="margin-bottom:1.25rem">Government ID</h3>
    <form method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="upload_type" value="verification">
      <div class="form-group"><label for="document_type">Document Type *</label><select id="document_type" name="document_type" class="form-control" required><option value="">Select document</option><option>National ID</option><option>Driver's License</option><option>TIN ID</option><option>Passport</option><option>Other Government ID</option></select></div>
      <div class="form-group"><label for="document">File *</label><input id="document" type="file" name="document" class="form-control" accept="image/jpeg,image/png,application/pdf" required><small class="form-text">JPG, PNG, or PDF, maximum 5MB.</small></div>
      <button class="btn btn-primary" type="submit">Submit for Review</button>
    </form>
  </div>
  <div class="card">
    <h3 style="margin-bottom:1.25rem">Certification</h3>
    <form method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="upload_type" value="certification">
      <div class="form-group"><label for="cert_name">Certification Name *</label><input id="cert_name" name="cert_name" class="form-control" placeholder="TESDA NC II" required></div>
      <div class="form-group"><label for="issuing_body">Issuing Body</label><input id="issuing_body" name="issuing_body" class="form-control" placeholder="TESDA"></div>
      <div class="form-group"><label for="category_id">Related Skill</label><select id="category_id" name="category_id" class="form-control"><option value="">Optional</option><?php foreach ($categories as $category): ?><option value="<?= $category['id'] ?>"><?= e($category['name']) ?></option><?php endforeach; ?></select></div>
      <div class="form-group"><label for="certificate">Certificate File *</label><input id="certificate" type="file" name="certificate" class="form-control" accept="image/jpeg,image/png,application/pdf" required></div>
      <button class="btn btn-primary" type="submit">Submit Certification</button>
    </form>
  </div>
</div>

<div class="verification-grid" style="margin-top:1.5rem">
  <div class="card"><h3 style="margin-bottom:1rem">Verification Submissions</h3><?php if (!$verifications): ?><p>No verification documents submitted yet.</p><?php else: ?><div style="display:flex;flex-direction:column;gap:.75rem"><?php foreach ($verifications as $item): ?><div style="display:flex;justify-content:space-between;gap:1rem;align-items:center;border-bottom:1px solid var(--border);padding-bottom:.75rem"><a href="<?= BASE_URL ?>/api/serve_document.php?type=verification&id=<?= (int)$item['id'] ?>" target="_blank"><?= e($item['document_type']) ?></a><?= submissionBadge($item['status']) ?></div><?php endforeach; ?></div><?php endif; ?></div>
  <div class="card"><h3 style="margin-bottom:1rem">Certification Submissions</h3><?php if (!$certifications): ?><p>No certifications submitted yet.</p><?php else: ?><div style="display:flex;flex-direction:column;gap:.75rem"><?php foreach ($certifications as $item): ?><div style="display:flex;justify-content:space-between;gap:1rem;align-items:center;border-bottom:1px solid var(--border);padding-bottom:.75rem"><div><a href="<?= BASE_URL ?>/api/serve_document.php?type=certification&id=<?= (int)$item['id'] ?>" target="_blank"><?= e($item['cert_name']) ?></a><small style="display:block;color:var(--text-muted)"><?= e($item['issuing_body'] ?: ($item['category_name'] ?? '')) ?></small></div><?= submissionBadge($item['status']) ?></div><?php endforeach; ?></div><?php endif; ?></div>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
