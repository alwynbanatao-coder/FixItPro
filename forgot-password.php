<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
redirectIfLoggedIn();
$pdo=getDB();$error='';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $email=is_string($_POST['email']??null)?trim($_POST['email']):'';
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) $error='Please enter a valid email address.';
    else {
        $q=$pdo->prepare('SELECT id FROM users WHERE email=? AND is_active=1 LIMIT 1');$q->execute([$email]);$id=(int)$q->fetchColumn();
        if ($id) {
            try { sendAccountToken($pdo,$id,'reset'); }
            catch(Throwable $exception) { error_log('Password recovery email unavailable or rate limited.'); }
        }
        flash('success','If an account with that email exists, password reset instructions will be sent if delivery is available.');
        redirect('/forgot-password.php');
    }
}
$pageTitle = 'Forgot Password';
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
      <h1 style="font-size:1.75rem">Reset your password</h1>
      <p style="margin-top:.375rem">Enter your email to receive a reset link.</p>
    </div>

    <div class="card">
      <?php if ($error): ?>
      <div class="alert alert-danger"><?= e($error) ?></div>
      <?php endif; ?>
      <?php $success = getFlash('success'); if ($success): ?>
      <div class="alert alert-success"><?= e($success) ?></div>
      <?php endif; ?>

      <form method="POST" action="" data-loading>
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

        <div class="form-group">
          <label for="email">Email Address</label>
          <input id="email" type="email" name="email" class="form-control" placeholder="you@example.com" required value="<?= e(is_string($_POST['email'] ?? null) ? $_POST['email'] : '') ?>">
        </div>

        <button type="submit" class="btn btn-primary btn-full btn-lg">Send reset link</button>
      </form>

      <p class="text-center" style="font-size:.875rem;margin-top:1.5rem">
        <a href="<?= BASE_URL ?>/login.php" style="font-weight:600">Back to sign in</a>
      </p>
    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
