<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
redirectIfLoggedIn();

if (!empty($_GET['redirect'])) {
    $redirectUrl = trim($_GET['redirect']);
    if (str_starts_with($redirectUrl, '/') || str_starts_with($redirectUrl, BASE_URL)) {
        $_SESSION['redirect_after_login'] = $redirectUrl;
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!$email || !$password) {
        $error = 'Please fill in all fields.';
    } else {
        $pdo = getDB();

        $lockoutStmt = $pdo->prepare('SELECT COUNT(*) AS failed_count, MIN(attempted_at) AS oldest_attempt FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at >= NOW() - INTERVAL ? MINUTE');
        $lockoutStmt->execute([$email, LOGIN_LOCKOUT_MINUTES]);
        $lockout = $lockoutStmt->fetch();

        if ((int)($lockout['failed_count'] ?? 0) >= MAX_LOGIN_ATTEMPTS) {
            $oldestAttempt = $lockout['oldest_attempt'] ?? null;
            $remainingMinutes = 1;
            if ($oldestAttempt) {
                $elapsedSeconds = max(0, time() - strtotime($oldestAttempt));
                $remainingSeconds = max(0, (LOGIN_LOCKOUT_MINUTES * 60) - $elapsedSeconds);
                $remainingMinutes = max(1, (int)ceil($remainingSeconds / 60));
            }
            $error = 'Too many failed attempts. Please try again in ' . $remainingMinutes . ' minute' . ($remainingMinutes === 1 ? '' : 's') . '.';
        } else {
            $stmt = $pdo->prepare('SELECT * FROM users WHERE (email = ? OR (role = "admin" AND name = ?)) AND is_active = 1 LIMIT 1');
            $stmt->execute([$email, $email]);
            $user = $stmt->fetch();
            $passwordValid = $user && password_verify($password, $user['password']);

            $pdo->prepare('INSERT INTO login_attempts (email, ip_address, success) VALUES (?, ?, ?)')->execute([
                $email,
                $_SERVER['REMOTE_ADDR'] ?? null,
                $passwordValid ? 1 : 0,
            ]);

            if ($passwordValid) {
                if (empty($user['is_active'])) {
                    $error = 'Your account has been deactivated or suspended. Please contact support.';
                } else {
                    $remember = !empty($_POST['remember']);

                    // A valid trusted device token skips login OTP for customers and workers (admins always need OTP)
                    if ($user['role'] !== ROLE_ADMIN && verifyTrustedDeviceToken((int)$user['id'])) {
                        if ($remember) {
                            issueTrustedDeviceToken((int)$user['id']);
                        }
                        loginUser($user);
                        flash('success', 'Welcome back, ' . $user['name'] . '!');
                        $target = $_SESSION['redirect_after_login'] ?? null;
                        unset($_SESSION['redirect_after_login']);
                        if ($target) {
                            redirect($target);
                        }
                        redirectToDashboard();
                    }

                    $_SESSION['pending_user']    = $user;
                    $_SESSION['otp_mode']        = 'login';
                    $_SESSION['login_otp']       = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    $_SESSION['otp_time']        = time();
                    $_SESSION['otp_attempts']    = 0;
                    $_SESSION['remember_device'] = $remember;

                    // Local dev/demo fallback: mail() may not work, so the code is also logged to storage/mail_log.txt for testing. Do not display it in the browser.
                    $otpHtml = '<p>Your FixItPro verification code is <strong>' . e($_SESSION['login_otp']) . '</strong>.</p><p>This code expires in 5 minutes.</p>';
                    sendAppEmail($email, 'Your FixItPro verification code', $otpHtml);
                    redirect('/verify_otp.php');
                }
            } else {
                $error = 'Invalid email or password.';
            }
        }
    }
}

$pageTitle = 'Log In';
include __DIR__ . '/includes/header.php';
?>

<style>
.auth-split { display:grid; grid-template-columns:1fr 1fr; min-height:100vh; }
.auth-panel-brand {
  background: var(--gradient-primary);
  display:flex; flex-direction:column; align-items:flex-start; justify-content:center;
  padding:3rem 3.5rem; position:relative; overflow:hidden;
}
.auth-panel-brand::before {
  content:''; position:absolute; top:-80px; right:-80px;
  width:320px; height:320px; border-radius:50%;
  background:rgba(255,255,255,0.07);
}
.auth-panel-brand::after {
  content:''; position:absolute; bottom:-100px; left:-60px;
  width:280px; height:280px; border-radius:50%;
  background:rgba(255,255,255,0.05);
}
.auth-panel-brand .brand-logo { height:64px; width:auto; margin-bottom:2.5rem; filter:brightness(0) invert(1); }
.auth-panel-brand h2 { font-size:clamp(1.6rem,2.5vw,2.25rem); font-weight:800; color:#fff; line-height:1.2; margin-bottom:1rem; }
.auth-panel-brand .brand-sub { color:rgba(255,255,255,0.8); font-size:1rem; margin-bottom:2.5rem; }
.auth-feature { display:flex; align-items:center; gap:.875rem; margin-bottom:1.25rem; }
.auth-feature-icon { width:36px; height:36px; border-radius:50%; background:rgba(255,255,255,0.18); display:flex; align-items:center; justify-content:center; flex-shrink:0; font-size:1rem; }
.auth-feature-text { color:rgba(255,255,255,0.9); font-size:.95rem; font-weight:500; }
.auth-panel-form {
  display:flex; align-items:center; justify-content:center;
  padding:2.5rem 2rem; background:var(--bg-primary);
  overflow-y:auto;
}
.auth-form-inner {
  width:100%; max-width:440px;
  background:var(--bg-card);
  border:1px solid var(--border);
  border-radius:var(--radius-xl);
  padding:2.5rem 2.25rem;
  box-shadow:var(--shadow-sm);
}
@media(max-width:768px){
  .auth-split { grid-template-columns:1fr; }
  .auth-panel-brand { display:none; }
  .auth-panel-form { padding:4.5rem 1rem 2rem; }
  .auth-form-inner { border:none; box-shadow:none; padding:1rem 0.5rem; background:transparent; }
}
</style>

<div class="auth-split">
  <!-- ── Brand Panel ── -->
  <div class="auth-panel-brand">
    <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" class="brand-logo">
    <h2>Your trusted home<br>service platform.</h2>
    <p class="brand-sub">Sign in and get things done — fast, safe, and reliable.</p>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('checkmark', 18) ?></div>
      <span class="auth-feature-text">Verified skilled workers near you</span>
    </div>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('pin', 18) ?></div>
      <span class="auth-feature-text">Real-time GPS tracking</span>
    </div>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('star', 18) ?></div>
      <span class="auth-feature-text">Ratings & reviews you can trust</span>
    </div>
    <div class="auth-feature">
      <div class="auth-feature-icon"><?= svgIcon('lock', 18) ?></div>
      <span class="auth-feature-text">Cash on service & OTP verification</span>
    </div>
  </div>

  <!-- ── Form Panel ── -->
  <div class="auth-panel-form">
    <div class="auth-form-inner">
      <div style="margin-bottom:2rem">
        <h1 style="font-size:1.875rem;margin-bottom:.375rem">Welcome back <?= svgIcon('wave', 28, 'icon-md') ?></h1>
        <p>Sign in to your FixItPro account</p>
      </div>

      <?php if ($error): ?>
      <div class="alert alert-danger"><?= e($error) ?></div>
      <?php endif; ?>
      <?php $success = getFlash('success'); if ($success): ?>
      <div class="alert alert-success"><?= e($success) ?></div>
      <?php endif; ?>
      <?php $info = getFlash('info'); if ($info): ?>
      <div class="alert alert-info"><?= e($info) ?></div>
      <?php endif; ?>

      <form method="POST" action="" data-loading id="loginForm">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

        <div class="form-group">
          <label for="email">Email Address</label>
          <input id="email" type="email" name="email" class="form-control"
                 placeholder="you@example.com" required autocomplete="email"
                 value="<?= e($_POST['email'] ?? '') ?>">
        </div>

        <div class="form-group">
          <label for="password">Password</label>
          <input id="password" type="password" name="password" class="form-control"
                 placeholder="Your password" required autocomplete="current-password">
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1.5rem">
          <label style="display:inline-flex;align-items:center;gap:0.5rem;font-size:0.875rem;cursor:pointer;margin:0;color:var(--text-secondary);user-select:none;">
            <input type="checkbox" name="remember" value="1" id="rememberMe" style="width:16px;height:16px;accent-color:var(--color-primary);cursor:pointer;">
            <span>Remember me</span>
          </label>
          <a href="<?= BASE_URL ?>/forgot-password.php" style="font-size:.875rem">Forgot password?</a>
        </div>

        <button type="submit" class="btn btn-primary btn-full btn-lg" id="loginBtn">Sign In</button>
      </form>

      <div style="display:flex;align-items:center;margin:1.75rem 0">
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
        <span style="padding:0 1rem;color:var(--text-muted);font-size:.875rem">OR</span>
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
      </div>

      <a href="<?= BASE_URL ?>/google_login.php" style="display:flex;align-items:center;justify-content:center;gap:.75rem;width:100%;padding:.875rem;border:1px solid var(--border);border-radius:var(--radius-md);background:var(--bg-secondary);color:var(--text-primary);text-decoration:none;font-weight:500;transition:all .2s;margin-bottom:1.75rem" onmouseover="this.style.background='var(--border)'" onmouseout="this.style.background='var(--bg-secondary)'">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 48 48"><path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8c-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C12.955 4 4 12.955 4 24s8.955 20 20 20s20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z"/><path fill="#FF3D00" d="m6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C16.318 4 9.656 8.337 6.306 14.691z"/><path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.409-5.192l-6.19-5.238A11.91 11.91 0 0 1 24 36c-5.222 0-9.654-3.343-11.303-8l-6.571 4.819C9.656 39.663 16.318 44 24 44z"/><path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303a12.04 12.04 0 0 1-4.087 5.571l.003-.002l6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z"/></svg>
        Sign in with Google
      </a>

      <p class="text-center" style="font-size:.875rem">
        Don't have an account? <a href="<?= BASE_URL ?>/register.php" style="font-weight:600">Create one →</a>
      </p>

    </div>
  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
