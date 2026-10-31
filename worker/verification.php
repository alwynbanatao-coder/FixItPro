<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_WORKER);
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();
$categories = $pdo->query('SELECT id,name FROM categories WHERE is_active=1 ORDER BY name')->fetchAll();
$error = '';
$success = '';

require_once __DIR__ . '/../includes/upload_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['upload_type'] ?? '';
    try {
        if ($action === 'verification') {
            $documentType = trim($_POST['document_type'] ?? '');
            if ($documentType === '') throw new RuntimeException('Select a document type.');
            if (empty($_FILES['document']['name'])) throw new RuntimeException('Choose a verification document to upload.');
            $path = handleSecureUpload($_FILES['document'], 'verifications', ['image/jpeg', 'image/png', 'application/pdf']);
            $pdo->prepare('INSERT INTO worker_verifications (worker_id,document_type,file_path,status) VALUES (?,?,?,?)')->execute([$wp['id'], $documentType, $path, 'pending']);
            $success = 'Verification document submitted for review.';
        } elseif ($action === 'certification') {
            $certName = trim($_POST['cert_name'] ?? '');
            $issuingBody = trim($_POST['issuing_body'] ?? '');
            $categoryId = (int)($_POST['category_id'] ?? 0) ?: null;
            if ($certName === '') throw new RuntimeException('Certification name is required.');
            if (empty($_FILES['certificate']['name'])) throw new RuntimeException('Choose a certificate file to upload.');
            $path = handleSecureUpload($_FILES['certificate'], 'certifications', ['image/jpeg', 'image/png', 'application/pdf']);
            $pdo->prepare('INSERT INTO worker_certifications (worker_id,category_id,cert_name,issuing_body,file_path,status) VALUES (?,?,?,?,?,?)')->execute([$wp['id'], $categoryId, $certName, $issuingBody ?: null, $path, 'pending']);
            $success = 'Certification submitted for review.';
        } else {
            throw new RuntimeException('Invalid upload request.');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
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
