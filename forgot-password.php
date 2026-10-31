<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/app_url.php';
redirectIfLoggedIn();

$pdo = getDB();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $email = trim($_POST['email'] ?? '');

    if ($email === '') {
        $error = 'Please enter your email address.';
    } else {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            $token = bin2hex(random_bytes(32));
            try {
                $resetUrl = buildTrustedAppUrl(
                    defined('APP_URL') ? APP_URL : '',
                    BASE_URL,
                    APP_ENV,
                    'reset-password.php',
                    ['token' => $token]
                );
            } catch (Throwable $e) {
                error_log('Password reset email not sent: APP_URL configuration is missing or invalid.');
                $resetUrl = null;
            }

            if ($resetUrl !== null) {
                $tokenHash = hash('sha256', $token);
                $expiresAt = date('Y-m-d H:i:s', strtotime('+30 minutes'));

                $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
                    ->execute([$user['id'], $tokenHash, $expiresAt]);

                $subject = 'Reset your FixItPro password';
                $bodyHtml = "<p>Hi " . e($user['name']) . ",</p>" .
                            "<p>We received a request to reset your password. If you didn't make this request, you can safely ignore this email.</p>" .
                            "<p><a href=\"" . e($resetUrl) . "\">Click here to reset your password</a></p>" .
                            "<p>This link expires in 30 minutes.</p>";

                try {
                    $emailSent = sendAppEmail($user['email'], $subject, $bodyHtml, false);
                } catch (Throwable $e) {
                    $emailSent = false;
                }

                if (!$emailSent) {
                    $pdo->prepare('UPDATE password_resets SET used = 1 WHERE token_hash = ? AND used = 0')
                        ->execute([$tokenHash]);
                    error_log('Password reset email delivery failed; generated token invalidated.');
                }
            }
        }

        flash('success', 'If an account with that email exists, password reset instructions will be sent if delivery is available.');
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
          <input id="email" type="email" name="email" class="form-control" placeholder="you@example.com" required value="<?= e($_POST['email'] ?? '') ?>">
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
