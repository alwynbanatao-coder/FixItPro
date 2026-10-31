<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/account_deletion.php';
requireLogin(ROLE_CUSTOMER);
$user = getCurrentUser();
$pdo  = getDB();

$error = ''; $success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_account_deletion') {
    verifyCsrf();
    try {
        $requestId = submitAccountDeletionRequest($pdo, (int)$user['id']);
        flash('success', 'Your account deletion request #' . $requestId . ' was sent to the administrator for review.');
    } catch (Throwable $exception) {
        error_log('Account deletion request failed: ' . $exception->getMessage());
        flash('error', 'We could not submit your request. Please try again or contact support.');
    }
    redirect('/customer/profile.php');
}

$pendingDeletionRequest = null;
try {
    $deletionRequestStmt = $pdo->prepare("
        SELECT id, requested_at
        FROM account_deletion_requests
        WHERE user_id=? AND status='pending'
        ORDER BY id DESC
        LIMIT 1
    ");
    $deletionRequestStmt->execute([(int)$user['id']]);
    $pendingDeletionRequest = $deletionRequestStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) {
    error_log('Account deletion request lookup error: ' . $e->getMessage());
    $pendingDeletionRequest = null;
}

// Stats
$stmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE customer_id=? AND status='completed'");
$stmt->execute([$user['id']]);
$totalCompleted = $stmt->fetchColumn();


function isValidFullName($name) {
    $trimmed = trim((string)$name);
    if ($trimmed === '') return false;
    if (preg_match('/\s+/', $trimmed) === 0) return false;
    return preg_match('/^[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+(?:\s+[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+)+$/u', $trimmed) === 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $name    = trim($_POST['name'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');

    if (!isValidFullName($name)) {
        $error = 'Please enter your full name (first and last name).';
    } else {
        $pdo->prepare('UPDATE users SET name=?, phone=?, address=? WHERE id=?')
            ->execute([$name, $phone, $address, $user['id']]);
        
        // Handle password update if provided
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        
        if ($newPassword) {
            if (!$currentPassword) {
                $error = 'Please enter your current password to set a new one.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'New passwords do not match.';
            } elseif (strlen($newPassword) < 6) {
                $error = 'New password must be at least 6 characters.';
            } else {
                $stmt = $pdo->prepare('SELECT password FROM users WHERE id=?');
                $stmt->execute([$user['id']]);
                $dbPass = $stmt->fetchColumn();
                
                if (!password_verify($currentPassword, $dbPass)) {
                    $error = 'Current password is incorrect.';
                } else {
                    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                    $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([$hash, $user['id']]);
                    revokeTrustedDeviceToken((int)$user['id']);
                    $success = 'Profile and password updated successfully.';
                }
            }
        }
        
        if (!$error && !$success) {
            $success = 'Profile updated successfully.';
        }
        
        // Refresh session data
        $_SESSION['user_name'] = $name;
        $user = getCurrentUser();
    }
}

$pageTitle = 'My Profile';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>My Profile</h1><p>Manage your personal information and contact details.</p></div>
</div>

<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>

<style>
.profile-layout-grid {
  display: grid;
  grid-template-columns: 280px 1fr;
  gap: 1.5rem;
}
.profile-layout-grid > * {
  min-width: 0;
}
.profile-layout-grid .card {
  min-width: 0;
  overflow-wrap: anywhere;
  word-break: break-word;
}
@media (max-width: 768px) {
  .profile-layout-grid {
    grid-template-columns: 1fr;
    gap: 1rem;
  }
}
</style>

<div class="profile-layout-grid">
  <!-- Profile Card -->
  <div>
    <div class="card text-center" style="margin-bottom:1rem">
      <div class="worker-avatar" style="width:72px;height:72px;font-size:1.75rem;margin:0 auto 1rem;">
        <?= strtoupper(substr($user['name'],0,1)) ?>
      </div>
      <h3><?= e($user['name']) ?></h3>
      <p style="font-size:.875rem;margin:.25rem 0"><?= e($user['email']) ?></p>
      
      <div style="display:flex;justify-content:center;gap:1.5rem;margin-top:1.5rem">
        <div style="text-align:center">
          <div style="font-size:1.25rem;font-weight:700"><?= $totalCompleted ?></div>
          <div style="font-size:.75rem;color:var(--text-muted)">Jobs Booked</div>
        </div>
      </div>
    </div>
  </div>

  <!-- Edit Form -->
  <div class="card">
    <h3 style="margin-bottom:1.5rem">Edit Profile</h3>
    <form method="POST" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

      <div class="form-group">
        <label for="name">Full Name *</label>
        <input id="name" type="text" name="name" class="form-control" value="<?= e($user['name'] ?? '') ?>" required>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label for="phone">Phone Number</label>
          <input id="phone" type="tel" name="phone" class="form-control" value="<?= e($user['phone'] ?? '') ?>" placeholder="09XXXXXXXXX">
        </div>
      </div>

      <div class="form-group">
        <label for="address">Full Address / Location</label>
        <textarea id="address" name="address" class="form-control" rows="3" placeholder="e.g. 123 Main St, Bacolod City"><?= e($user['address'] ?? '') ?></textarea>
        <small style="color:var(--text-muted);font-size:.75rem;margin-top:.25rem;display:block">Providing a complete address helps workers find you faster when you book a service.</small>
      </div>

      <hr style="margin:2rem 0; border:none; border-top:1px solid var(--border);">
      <h4 style="margin-bottom:1rem">Change Password <span style="font-size:0.75rem;color:var(--text-muted);font-weight:normal">(Optional)</span></h4>
      
      <div class="form-group">
        <label for="current_password">Current Password</label>
        <input id="current_password" type="password" name="current_password" class="form-control" placeholder="Leave blank to keep current">
      </div>
      <div class="form-row">
        <div class="form-group">
          <label for="new_password">New Password</label>
          <input id="new_password" type="password" name="new_password" class="form-control" placeholder="Min. 6 characters">
        </div>
        <div class="form-group">
          <label for="confirm_password">Confirm New Password</label>
          <input id="confirm_password" type="password" name="confirm_password" class="form-control" placeholder="Min. 6 characters">
        </div>
      </div>

      <button type="submit" class="btn btn-primary btn-lg mt-2">Save Profile</button>
    </form>
  </div>
</div>

<div class="card" style="margin-top:1.5rem">
  <h3>Account deletion</h3>
  <p>Request that an administrator review deletion of your account and associated information. This does not delete data automatically.</p>
  <?php if ($pendingDeletionRequest): ?>
    <p class="alert alert-info">Request #<?= (int)$pendingDeletionRequest['id'] ?> is pending administrator review.</p>
  <?php else: ?>
    <form method="POST" data-confirm="Send an account deletion request to the administrator? Your account will not be deleted immediately.">
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
      <input type="hidden" name="action" value="request_account_deletion">
      <button type="submit" class="btn btn-outline">Request account deletion</button>
    </form>
  <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
