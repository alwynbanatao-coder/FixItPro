<?php
require_once __DIR__ . '/includes/auth.php';

$pdo = getDB();
$token = $_GET['token'] ?? '';
$error = '';

$verification = null;
if ($token !== '') {
    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare('SELECT ev.*, u.id AS user_id, u.email, u.name FROM email_verifications ev JOIN users u ON u.id = ev.user_id WHERE ev.token_hash = ? AND ev.used = 0 AND ev.expires_at > NOW() LIMIT 1');
    $stmt->execute([$tokenHash]);
    $verification = $stmt->fetch();
}

if ($verification) {
    $pdo->prepare('UPDATE users SET email_verified_at = NOW() WHERE id = ?')->execute([$verification['user_id']]);
    $pdo->prepare('UPDATE email_verifications SET used = 1 WHERE user_id = ? AND used = 0')->execute([$verification['user_id']]);
    flash('success', 'Your email has been verified successfully.');
    if (isLoggedIn()) {
        redirectToDashboard();
    }
    redirect('/login.php');
}

$pageTitle = 'Verify Email';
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
      <h1 style="font-size:1.75rem">Email verification</h1>
      <p style="margin-top:.375rem">This verification link is no longer valid.</p>
    </div>

    <div class="card">
      <div class="alert alert-danger">This verification link is invalid or has expired.</div>
      <p class="text-center" style="margin-top:1rem; margin-bottom:1rem;">
        <a href="<?= BASE_URL ?>/resend-verification.php" class="btn btn-primary btn-full">Request a new verification email</a>
      </p>
      <p class="text-center" style="font-size:.875rem;margin:0">
        <a href="<?= BASE_URL ?>/login.php" style="font-weight:600">Back to log in</a>
      </p>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
