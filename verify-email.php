<?php
require_once __DIR__ . '/includes/auth.php';
$pdo = getDB();
try {
    consumeAccountToken($pdo, $_GET['token'] ?? null, 'verify');
    flash('success', 'Your email has been verified successfully.');
    if (isLoggedIn()) redirectToDashboard();
    redirect('/login.php');
} catch (Throwable $exception) {
    if (!$exception instanceof DomainException) error_log('Email verification transaction could not be completed.');
}
$pageTitle = 'Verify Email';
include __DIR__ . '/includes/header.php';
?>

<main class="auth-secondary" id="main-content" tabindex="-1">
  <aside class="auth-secondary-brand" aria-label="Email verification">
    <a href="<?= BASE_URL ?>/"><img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" class="brand-logo"></a>
    <h2>Secure your account.</h2>
    <p>Email verification helps protect your FixItPro account and bookings.</p>
  </aside>
  <div class="auth-secondary-body">
    <div class="auth-intro"><h1>Email verification</h1><p>This verification link is no longer valid.</p></div>

    <div class="card">
      <div class="alert alert-danger" role="alert">This verification link is invalid or has expired.</div>
      <?php if (isLoggedIn()): ?>
      <form method="POST" action="<?= BASE_URL ?>/resend-verification.php" style="margin:1rem 0;">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <button type="submit" class="btn btn-primary btn-full btn-lg">Send a new verification email</button>
      </form>
      <p class="text-center" style="font-size:.875rem;margin:0">
        <a href="<?= BASE_URL ?>/" style="font-weight:600">Return to dashboard</a>
      </p>
      <?php else: ?>
      <p style="font-size:.875rem;color:var(--text-secondary);margin:1rem 0;">Sign in to your account and click <strong>Resend verification email</strong> on your dashboard banner to receive a fresh link.</p>
      <p class="text-center" style="margin:0;">
        <a href="<?= BASE_URL ?>/login.php" class="btn btn-primary btn-full btn-lg">Sign in to resend verification</a>
      </p>
      <?php endif; ?>
    </div>
  </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
