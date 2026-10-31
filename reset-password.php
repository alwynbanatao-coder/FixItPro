<?php
require_once __DIR__ . '/includes/auth.php';
redirectIfLoggedIn();

$pdo = getDB();
$token = $_GET['token'] ?? '';
$error = '';

$resetRecord = null;
if ($token !== '') {
    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare('SELECT pr.*, u.id AS user_id, u.email, u.name FROM password_resets pr JOIN users u ON u.id = pr.user_id WHERE pr.token_hash = ? AND pr.used = 0 AND pr.expires_at > NOW() LIMIT 1');
    $stmt->execute([$tokenHash]);
    $resetRecord = $stmt->fetch();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $token = $_POST['token'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($token === '') {
        $error = 'Missing reset token.';
    } elseif (strlen($newPassword) < 6) {
        $error = 'Password must be at least 6 characters.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } else {
        $tokenHash = hash('sha256', $token);
        $stmt = $pdo->prepare('SELECT pr.*, u.id AS user_id, u.email, u.name FROM password_resets pr JOIN users u ON u.id = pr.user_id WHERE pr.token_hash = ? AND pr.used = 0 AND pr.expires_at > NOW() LIMIT 1');
        $stmt->execute([$tokenHash]);
        $resetRecord = $stmt->fetch();

        if (!$resetRecord) {
            $error = 'This reset link is invalid or expired.';
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$newHash, $resetRecord['user_id']]);
            revokeTrustedDeviceToken((int)$resetRecord['user_id']);
            $pdo->prepare('UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0 AND expires_at > NOW()')->execute([$resetRecord['user_id']]);
            flash('success', 'Your password has been reset. Please sign in.');
            redirect('/login.php');
        }
    }
}

$pageTitle = 'Reset Password';
include __DIR__ . '/includes/header.php';
?>

<div style="min-height:100vh;display:flex;align-items:center;justify-content:center;padding:5rem 1.5rem 2rem;position:relative;overflow:hidden">
  <div class="hero-bg" style="position:fixed">
    <div class="hero-orb hero-orb-1" style="opacity:.08"></div>
    <div class="hero-orb hero-orb-2" style="opacity:.08"></div>
  </div>

  <div style="width:100%;max-width:440px;position:relative;z-index:1">
    <div class="text-center mb-3">
      <a href="<?= BASE_URL ?>/" class="nav-logo" style="display:inline-flex;justify-content:center;margin-bottom:1.5rem">
        <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" style="height: 80px; width: auto; object-fit: contain;">
      </a>
      <h1 style="font-size:1.75rem">Create a new password</h1>
      <p style="margin-top:.375rem">Choose a strong password for your account.</p>
    </div>

    <div class="card">
      <?php if ($error): ?>
      <div class="alert alert-danger"><?= e($error) ?></div>
      <?php endif; ?>

      <?php if (!$resetRecord): ?>
      <p style="margin:0 0 1rem;">This reset link is invalid or expired.</p>
      <a href="<?= BASE_URL ?>/forgot-password.php" class="btn btn-primary btn-full">Request a new reset link</a>
      <p class="text-center" style="font-size:.875rem;margin-top:1rem">
        <a href="<?= BASE_URL ?>/login.php" style="font-weight:600">Back to sign in</a>
      </p>
      <?php else: ?>
      <form method="POST" action="" data-loading>
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="token" value="<?= e($token) ?>">

        <div class="form-group">
          <label for="new_password">New Password</label>
          <input id="new_password" type="password" name="new_password" class="form-control" placeholder="Minimum 6 characters" required>
        </div>

        <div class="form-group">
          <label for="confirm_password">Confirm Password</label>
          <input id="confirm_password" type="password" name="confirm_password" class="form-control" placeholder="Repeat your new password" required>
        </div>

        <button type="submit" class="btn btn-primary btn-full btn-lg">Reset password</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
