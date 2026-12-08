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

<main class="auth-secondary" id="main-content" tabindex="-1">
  <aside class="auth-secondary-brand" aria-label="Account recovery">
    <a href="<?= BASE_URL ?>/"><img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" class="brand-logo"></a>
    <h2>A fresh start for your account.</h2>
    <p>Choose a new password to protect your FixItPro account.</p>
  </aside>
  <div class="auth-secondary-body">
    <div class="auth-intro">
      <h1>Create a new password</h1>
      <p>Choose a strong password for your account.</p>
    </div>

    <div class="card">
      <?php if ($error): ?>
      <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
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
          <div class="auth-password-field"><input id="new_password" type="password" name="new_password" class="form-control" placeholder="Minimum 8 characters" minlength="8" required autocomplete="new-password"><button type="button" class="password-toggle-btn" aria-label="Show new password" aria-controls="new_password" aria-pressed="false" onclick="toggleRecoveryPassword('new_password', this)"><?= svgIcon('eye', 18) ?></button></div>
        </div>

        <div class="form-group">
          <label for="confirm_password">Confirm Password</label>
          <div class="auth-password-field"><input id="confirm_password" type="password" name="confirm_password" class="form-control" placeholder="Repeat your new password" required autocomplete="new-password"><button type="button" class="password-toggle-btn" aria-label="Show confirmation password" aria-controls="confirm_password" aria-pressed="false" onclick="toggleRecoveryPassword('confirm_password', this)"><?= svgIcon('eye', 18) ?></button></div>
        </div>

        <button type="submit" class="btn btn-primary btn-full btn-lg">Reset password</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</main>
<script>
function toggleRecoveryPassword(id, button) {
  const input = document.getElementById(id);
  if (!input) return;
  const showing = input.type === 'password';
  input.type = showing ? 'text' : 'password';
  button.setAttribute('aria-pressed', String(showing));
  button.setAttribute('aria-label', (showing ? 'Hide ' : 'Show ') + (id === 'new_password' ? 'new password' : 'confirmation password'));
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
