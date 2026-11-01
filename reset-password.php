<?php
require_once __DIR__ . '/includes/auth.php';
redirectIfLoggedIn();
$pdo=getDB();$token=is_string($_GET['token']??null)?$_GET['token']:'';$error='';$resetRecord=null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $token=is_string($_POST['token']??null)?$_POST['token']:'';
    $password=is_string($_POST['new_password']??null)?$_POST['new_password']:'';
    $confirm=is_string($_POST['confirm_password']??null)?$_POST['confirm_password']:'';
    try {
        if(strlen($password)<8)throw new InvalidArgumentException('Password must be at least 8 characters.');
        if($password!==$confirm)throw new InvalidArgumentException('Passwords do not match.');
        consumeAccountToken($pdo,$token,'reset',$password);
        clearAuthChallenge();
        flash('success','Your password has been reset. Please sign in.');
        redirect('/login.php');
    } catch(Throwable $exception) {
        $error=$exception instanceof DomainException||$exception instanceof InvalidArgumentException?$exception->getMessage():'Could not reset your password. Please try again.';
        if(!$exception instanceof DomainException&&!$exception instanceof InvalidArgumentException)error_log('Password reset transaction failed.');
    }
}
if(preg_match('/^[a-f0-9]{64}$/D',$token)) {
    $q=$pdo->prepare('SELECT pr.id FROM password_resets pr JOIN users u ON u.id=pr.user_id WHERE pr.token_hash=? AND pr.used=0 AND pr.expires_at>NOW() AND u.is_active=1 LIMIT 1');
    $q->execute([hash('sha256',$token)]);$resetRecord=$q->fetch();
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
          <input id="new_password" type="password" name="new_password" class="form-control" placeholder="Minimum 8 characters" required>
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
