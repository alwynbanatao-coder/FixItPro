<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';

$mode = $_SESSION['otp_mode'] ?? 'login';

// Guards
if ($mode === 'login' && !isset($_SESSION['pending_user'])) {
    redirect('/login.php');
}
if ($mode === 'register' && !isset($_SESSION['pending_register'])) {
    redirect('/register.php');
}

$OTP_EXPIRY   = 300; // 5 minutes
$RESEND_COOLDOWN = 60; // 1 minute
$MAX_ATTEMPTS = 3;
$error        = '';

// ── Handle resend (POST action=resend) ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend') {
    verifyCsrf();

    // Rate-limit resends — max 5 per session
    $_SESSION['otp_resend_count'] = ($_SESSION['otp_resend_count'] ?? 0) + 1;
    if ($_SESSION['otp_resend_count'] > 5) {
        flash('error', 'Too many resend attempts. Please go back and try logging in again.');
        redirect('/verify_otp.php');
    }

    // Check if cooldown has passed before allowing resend (basic security)
    if ((time() - (int)($_SESSION['otp_time'] ?? 0)) < $RESEND_COOLDOWN) {
        flash('error', 'Please wait before requesting a new code.');
        redirect('/verify_otp.php');
    }
    
    $_SESSION['login_otp']    = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $_SESSION['otp_time']     = time();
    $_SESSION['otp_attempts'] = 0;

    $email = $mode === 'login' ? $_SESSION['pending_user']['email'] : $_SESSION['pending_register']['email'];
    $otpHtml = '<p>Your FixItPro verification code is <strong>' . e($_SESSION['login_otp']) . '</strong>.</p><p>This code expires in 5 minutes.</p>';
    sendAppEmail($email, 'Your FixItPro verification code', $otpHtml);
    redirect('/verify_otp.php');
}

// ── Generate OTP if not present ─────────────────────────────────
if (!isset($_SESSION['login_otp'])) {
    $_SESSION['login_otp']    = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $_SESSION['otp_time']     = time();
    $_SESSION['otp_attempts'] = 0;
}

$elapsed      = time() - (int)($_SESSION['otp_time'] ?? time());
$expired      = $elapsed >= $OTP_EXPIRY;
$attemptsUsed = (int)($_SESSION['otp_attempts'] ?? 0);
$attemptsLeft = max(0, $MAX_ATTEMPTS - $attemptsUsed);
$resendAvailable = $elapsed >= $RESEND_COOLDOWN || $attemptsLeft <= 0;

// ── Handle OTP verification (POST action=verify or default) ─────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? 'verify') === 'verify') {
    verifyCsrf();

    if ($expired) {
        $error = 'Your code has expired. Please request a new one below.';
    } elseif ($attemptsLeft <= 0) {
        $error = 'Too many failed attempts. Please request a new code.';
    } else {
        $enteredOtp = preg_replace('/[^0-9]/', '', trim($_POST['otp'] ?? ''));
        $_SESSION['otp_attempts']++;
        $attemptsLeft = max(0, $MAX_ATTEMPTS - (int)$_SESSION['otp_attempts']);

        if ($enteredOtp === (string)$_SESSION['login_otp']) {
            // ── SUCCESS ─────────────────────────────────────────
            if ($mode === 'login') {
                $user = $_SESSION['pending_user'];
                $trustDevice = !empty($_POST['trust_device']) || !empty($_SESSION['remember_device']);
                unset(
                    $_SESSION['pending_user'],
                    $_SESSION['login_otp'],
                    $_SESSION['otp_time'],
                    $_SESSION['otp_attempts'],
                    $_SESSION['otp_mode'],
                    $_SESSION['remember_device']
                );

                if ($trustDevice && ($user['role'] ?? '') !== ROLE_ADMIN) {
                    issueTrustedDeviceToken((int)$user['id']);
                }

                loginUser($user);
                flash('success', 'Welcome back, ' . $user['name'] . '!');
                redirectToDashboard();
            } else {
                // Register mode — create the account now
                $d   = $_SESSION['pending_register'];
                $pdo = getDB();

                $hash = $d['password']; // Already hashed in register.php before session storage
                $stmt = $pdo->prepare('INSERT INTO users (name,email,password,role,phone) VALUES (?,?,?,?,?)');
                $stmt->execute([$d['name'], $d['email'], $hash, $d['role'], $d['phone']]);
                $userId = $pdo->lastInsertId();

                // Handle worker profile + optional document
                if ($d['role'] === 'worker') {
                    $idDocument = $d['id_document_path'] ?? null;
                    // Backward compatibility with previous registration sessions
                    if (!$idDocument && !empty($d['id_document_tmp_path']) && file_exists($d['id_document_tmp_path'])) {
                        $verifDir = __DIR__ . '/assets/uploads/verifications/';
                        if (!is_dir($verifDir)) mkdir($verifDir, 0755, true);
                        $finalName = 'id_' . time() . '_' . rand(1000, 9999) . '.' . ($d['id_document_ext'] ?? 'jpg');
                        rename($d['id_document_tmp_path'], $verifDir . $finalName);
                        $idDocument = 'assets/uploads/verifications/' . $finalName;
                    }
                    $stmt = $pdo->prepare('INSERT INTO worker_profiles (user_id, id_document) VALUES (?, ?)');
                    $stmt->execute([$userId, $idDocument]);
                    $workerProfileId = $pdo->lastInsertId();
                    if ($idDocument) {
                        $vStmt = $pdo->prepare('INSERT INTO worker_verifications (worker_id, document_type, file_path, status) VALUES (?, ?, ?, ?)');
                        $vStmt->execute([$workerProfileId, 'Government ID', $idDocument, 'pending']);
                    }
                }

                $user = $pdo->prepare('SELECT * FROM users WHERE id = ?');
                $user->execute([$userId]);
                $user = $user->fetch();

                unset(
                    $_SESSION['pending_register'],
                    $_SESSION['login_otp'],
                    $_SESSION['otp_time'],
                    $_SESSION['otp_attempts'],
                    $_SESSION['otp_mode']
                );
                loginUser($user);

                $verificationEmailSent = false;
                $tokenHash = null;
                try {
                    $token = bin2hex(random_bytes(32));
                    $verificationUrl = buildTrustedAppUrl(
                        defined('APP_URL') ? APP_URL : '',
                        BASE_URL,
                        APP_ENV,
                        'verify-email.php',
                        ['token' => $token]
                    );
                    $tokenHash = hash('sha256', $token);
                    $pdo->prepare('INSERT INTO email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))')->execute([$userId, $tokenHash]);

                    $subject = 'Verify your FixItPro email address';
                    $bodyHtml = "<p>Hi " . e($d['name']) . ",</p>"
                              . "<p>Please verify your email address to finish setting up your account:</p>"
                              . "<p><a href=\"" . e($verificationUrl) . "\" style=\"display:inline-block;padding:10px 20px;background:#EA5800;color:#fff;text-decoration:none;border-radius:6px;font-weight:600;\">Verify Email Address</a></p>"
                              . "<p style=\"font-size:0.875rem;color:#666;\">Or copy and paste this link in your browser:<br><a href=\"" . e($verificationUrl) . "\">" . e($verificationUrl) . "</a></p>"
                              . "<p style=\"font-size:0.875rem;color:#999;\">This link expires in 24 hours.</p>";
                    $verificationEmailSent = sendAppEmail($d['email'], $subject, $bodyHtml, false);
                } catch (Throwable $e) {
                    error_log('Verification email could not be prepared or delivered; use the authenticated resend flow.');
                }

                if (!$verificationEmailSent) {
                    if ($tokenHash !== null) {
                        $pdo->prepare('UPDATE email_verifications SET used = 1 WHERE user_id = ? AND token_hash = ? AND used = 0')
                            ->execute([$userId, $tokenHash]);
                    }
                    error_log('Verification email delivery failed; account remains created and can request another verification email.');
                }

                if ($d['role'] === 'worker' && $verificationEmailSent) {
                    flash('info', 'Welcome to FixItPro, ' . $d['name'] . '! A verification email has been sent. Please verify your email before you go online and before customers can book you.');
                } elseif ($d['role'] === 'worker') {
                    flash('error', 'Your account was created, but we could not send the verification email. Sign in and request a new verification email from your dashboard.');
                } elseif ($verificationEmailSent) {
                    flash('success', 'Welcome to FixItPro, ' . $d['name'] . '! A verification email has been sent. Please verify your email before booking a service.');
                } else {
                    flash('error', 'Your account was created, but we could not send the verification email. Sign in and request a new verification email from your dashboard.');
                }
                redirectToDashboard();
            }
        } else {
            // Wrong code
            if ($attemptsLeft <= 0) {
                $error = 'Too many failed attempts. Please request a new code below.';
            } else {
                $pl    = $attemptsLeft === 1 ? '' : 's';
                $error = "Incorrect code — {$attemptsLeft} attempt{$pl} remaining.";
            }
        }
    }
}

// ── View vars ───────────────────────────────────────────────────
if ($mode === 'login') {
    $email = $_SESSION['pending_user']['email'];
    $name  = $_SESSION['pending_user']['name'];
    $pendingRole = $_SESSION['pending_user']['role'] ?? '';
} else {
    $email = $_SESSION['pending_register']['email'];
    $name  = $_SESSION['pending_register']['name'];
    $pendingRole = $_SESSION['pending_register']['role'] ?? '';
}

function maskEmail(string $email): string {
    [$local, $domain] = explode('@', $email, 2);
    $masked = substr($local, 0, 1) . str_repeat('*', max(2, strlen($local) - 1));
    return $masked . '@' . $domain;
}

$isDemoForwarded = defined('DEMO_OTP_OVERRIDE_EMAIL')
    && !empty(DEMO_OTP_OVERRIDE_EMAIL)
    && (str_ends_with(strtolower($email), '@example.com') || str_ends_with(strtolower($email), '@example.invalid'));
$destinationEmail = $isDemoForwarded ? DEMO_OTP_OVERRIDE_EMAIL : $email;
$maskedDestination = maskEmail($destinationEmail);
$maskedEmail  = maskEmail($email);
$otpTimeLeft  = max(0, $OTP_EXPIRY - (int)(time() - (int)($_SESSION['otp_time'] ?? time())));
$attemptsLeft = max(0, $MAX_ATTEMPTS - (int)($_SESSION['otp_attempts'] ?? 0));
$modeLabel    = $mode === 'register' ? 'Create Account' : 'Sign In';

$pageTitle = 'Two-Step Verification';
include __DIR__ . '/includes/header.php';
?>

<style>
/* ── OTP Page Styles ──────────────────────────────────────── */
.otp-wrapper {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 5rem 1.5rem 2rem;
    position: relative;
    overflow: hidden;
}
.otp-container {
    width: 100%;
    max-width: 460px;
    position: relative;
    z-index: 1;
}

/* 6-box input */
.otp-input-section {
    margin-bottom: 1.5rem;
}
.otp-input-label {
    font-size: .85rem;
    font-weight: 600;
    color: var(--text-muted);
    margin-bottom: .75rem;
    display: block;
    text-align: center;
    letter-spacing: .04em;
    text-transform: uppercase;
}
.otp-boxes {
    display: flex;
    gap: .55rem;
    justify-content: center;
}
.otp-box {
    width: 52px;
    height: 64px;
    text-align: center;
    font-size: 1.6rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    border-radius: 12px;
    border: 2px solid var(--border);
    background: var(--bg-secondary);
    color: var(--text-primary);
    outline: none;
    transition: border-color .2s, box-shadow .2s, transform .1s;
    -webkit-appearance: none;
    appearance: none;
}
.otp-box:focus {
    border-color: var(--color-primary);
    box-shadow: 0 0 0 3px rgba(59,130,246,.2);
    transform: scale(1.05);
}
.otp-box.filled {
    border-color: rgba(59,130,246,.6);
    background: rgba(59,130,246,.08);
}
.otp-box.error-shake {
    animation: shake .4s cubic-bezier(.36,.07,.19,.97);
    border-color: var(--color-danger);
}
@keyframes shake {
    0%,100% { transform: translateX(0); }
    20% { transform: translateX(-6px); }
    40% { transform: translateX(6px); }
    60% { transform: translateX(-4px); }
    80% { transform: translateX(4px); }
}

/* Attempt dots */
.attempt-dots {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: .4rem;
    margin-top: .875rem;
}
.attempt-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--color-primary);
    transition: background .3s, transform .2s;
}
.attempt-dot.used {
    background: rgba(239, 68, 68, 0.6);
    transform: scale(.8);
}

/* Resend */
.resend-section {
    text-align: center;
    margin-top: 1.25rem;
    font-size: .875rem;
    color: var(--text-muted);
}
.resend-section.hidden { display: none; }
.resend-btn {
    background: none;
    border: none;
    color: var(--color-primary);
    font-weight: 600;
    cursor: pointer;
    font-size: .875rem;
    padding: 0;
    text-decoration: underline;
    text-underline-offset: 2px;
    transition: opacity .2s;
}
.resend-btn:hover { opacity: .75; }
.resend-btn:disabled { opacity: .4; cursor: not-allowed; }

/* Mode badge */
.mode-badge {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    font-size: .75rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: .08em;
    padding: .3rem .8rem;
    border-radius: 20px;
    margin-bottom: 1rem;
}
.mode-badge.login-mode   { background: rgba(16,185,129,.12); color: #34d399; border: 1px solid rgba(16,185,129,.25); }
.mode-badge.register-mode { background: rgba(139,92,246,.12); color: #a78bfa; border: 1px solid rgba(139,92,246,.25); }
</style>

<div class="otp-wrapper">
  <div class="hero-bg" style="position:fixed">
    <div class="hero-orb hero-orb-1" style="opacity:.06"></div>
    <div class="hero-orb hero-orb-2" style="opacity:.06"></div>
    <div class="hero-orb hero-orb-3" style="opacity:.04"></div>
  </div>

  <div class="otp-container animate-up">

    <!-- Logo + Heading -->
    <div class="text-center mb-3">
      <a href="<?= BASE_URL ?>/" class="nav-logo" style="display:inline-flex;justify-content:center;margin-bottom:1.25rem">
        <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" style="height:72px;width:auto;object-fit:contain">
      </a>
      <div class="text-center" style="margin-bottom:.75rem">
        <span class="mode-badge <?= $mode ?>-mode" style="display:inline-flex;align-items:center;gap:.35rem;">
          <?= $mode === 'register' ? svgIcon('user', 14) . ' Registration' : svgIcon('lock', 14) . ' Login' ?>
          Verification
        </span>
      </div>
      <h1 style="font-size:1.6rem;margin-bottom:.375rem">Two-Step Verification</h1>
      <p style="color:var(--text-muted);font-size:.9rem">
        Code sent to <strong style="color:var(--text-primary)"><?= e($maskedEmail) ?></strong>
        <?php if ($isDemoForwarded): ?>
          <br><small style="color:var(--color-primary);font-size:.82rem">(Demo account forwarded to your Gmail: <?= e($maskedDestination) ?>)</small>
        <?php endif; ?>
      </p>
    </div>

    <!-- Error -->
    <?php if ($error): ?>
    <div class="alert alert-danger" id="errAlert" style="margin-bottom:1rem">
      <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <?= e($error) ?>
    </div>
    <?php endif; ?>

    <div class="alert alert-info" style="margin-bottom:1.25rem;display:flex;gap:.75rem;align-items:center">
      <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <span>We sent a 6-digit code to <strong><?= e($maskedEmail) ?></strong><?= $isDemoForwarded ? ' (forwarded to <strong>' . e($maskedDestination) . '</strong>)' : '' ?>. Enter it below.</span>
    </div>

    <!-- Card -->
    <div class="card">

      <!-- 6-box OTP input -->
      <div class="otp-input-section">
        <span class="otp-input-label">Enter your code</span>
        <div class="otp-boxes" id="otpBoxes">
          <input class="otp-box" type="text" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="off" id="otp-0" aria-label="Digit 1">
          <input class="otp-box" type="text" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="off" id="otp-1" aria-label="Digit 2">
          <input class="otp-box" type="text" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="off" id="otp-2" aria-label="Digit 3">
          <input class="otp-box" type="text" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="off" id="otp-3" aria-label="Digit 4">
          <input class="otp-box" type="text" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="off" id="otp-4" aria-label="Digit 5">
          <input class="otp-box" type="text" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="off" id="otp-5" aria-label="Digit 6">
        </div>

        <!-- Attempt dots -->
        <div class="attempt-dots" id="attemptDots">
          <?php for ($i = 0; $i < $MAX_ATTEMPTS; $i++): ?>
            <div class="attempt-dot <?= $i < ($MAX_ATTEMPTS - $attemptsLeft) ? 'used' : '' ?>"></div>
          <?php endfor; ?>
        </div>
        <?php if ($attemptsLeft < $MAX_ATTEMPTS && $attemptsLeft > 0): ?>
          <p class="text-center" style="font-size:.78rem;color:var(--text-muted);margin-top:.4rem">
            <?= $attemptsLeft ?> attempt<?= $attemptsLeft === 1 ? '' : 's' ?> remaining
          </p>
        <?php endif; ?>
      </div>

      <form method="POST" action="" id="otpForm">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="action"     value="verify">
        <input type="hidden" name="otp"        id="otpHidden">

        <?php if ($mode === 'login' && ($pendingRole ?? '') !== ROLE_ADMIN): ?>
        <div style="margin-bottom:1.25rem;display:flex;align-items:center;gap:.6rem;justify-content:center;">
          <input type="checkbox" name="trust_device" id="trustDeviceCheckbox" value="1" style="width:1.1rem;height:1.1rem;cursor:pointer;accent-color:var(--color-primary);">
          <label for="trustDeviceCheckbox" style="font-size:.875rem;color:var(--text-primary);cursor:pointer;user-select:none;font-weight:500;">
            Trust this device for 30 days
          </label>
        </div>
        <?php endif; ?>

        <button type="submit" class="btn btn-primary btn-full btn-lg" id="verifyBtn"
          <?= ($expired || $attemptsLeft <= 0) ? 'disabled' : '' ?>>
          <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="margin-right:.5rem"><path d="M20 6L9 17l-5-5"/></svg>
          Verify &amp; <?= $modeLabel ?>
        </button>
      </form>

      <!-- Resend -->
      <div class="resend-section <?= !$resendAvailable ? 'hidden' : '' ?>" id="resendSection">
        <form method="POST" action="" id="resendForm" style="display:inline">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="action"     value="resend">
          Didn't receive it?
          <button type="submit" class="resend-btn" id="resendBtn">Send a new code</button>
        </form>
      </div>
      <div class="resend-section <?= $resendAvailable ? 'hidden' : '' ?>" id="resendCountdownSection" style="color:var(--text-muted)">
        Resend available in <span id="resendTimer" style="font-weight:700;color:var(--text-primary)">--</span>s
      </div>

      <div class="text-center mt-3" style="font-size:.875rem">
        <a href="<?= BASE_URL ?>/logout.php" style="color:var(--text-muted);text-decoration:underline;text-underline-offset:2px">
          Cancel &amp; return to login
        </a>
      </div>
    </div>
  </div>
</div>

<script>
// ── Configuration ──────────────────────────────────────────
const OTP_EXPIRY    = <?= $OTP_EXPIRY ?>;
const RESEND_COOLDOWN = <?= $RESEND_COOLDOWN ?>;
const SERVER_TIME   = <?= time() ?>;
const OTP_ISSUE_TIME= <?= (int)($_SESSION['otp_time'] ?? time()) ?>;
const EXPIRED       = <?= $expired ? 'true' : 'false' ?>;
const ATTEMPTS_LEFT = <?= $attemptsLeft ?>;
const MAX_ATTEMPTS  = <?= $MAX_ATTEMPTS ?>;

// ── 6-box OTP Input ────────────────────────────────────────
const boxes   = document.querySelectorAll('.otp-box');
const hidden  = document.getElementById('otpHidden');
const form    = document.getElementById('otpForm');
const verifyBtn = document.getElementById('verifyBtn');

function getBoxValues() {
    return Array.from(boxes).map(b => b.value || '').join('');
}

function syncHidden() {
    hidden.value = getBoxValues();
}

function isComplete() {
    return getBoxValues().length === 6 && /^\d{6}$/.test(getBoxValues());
}

boxes.forEach((box, i) => {
    box.addEventListener('focus', () => box.select());

    box.addEventListener('input', (e) => {
        // Only allow digits
        const val = e.target.value.replace(/[^0-9]/g, '');
        box.value = val.slice(-1);
        box.classList.toggle('filled', !!box.value);
        syncHidden();

        if (box.value && i < boxes.length - 1) {
            boxes[i + 1].focus();
        }

        // Auto-submit when all filled
        if (isComplete() && !EXPIRED && ATTEMPTS_LEFT > 0) {
            setTimeout(() => form.requestSubmit(), 180);
        }
    });

    box.addEventListener('keydown', (e) => {
        if (e.key === 'Backspace') {
            if (!box.value && i > 0) {
                boxes[i - 1].value = '';
                boxes[i - 1].classList.remove('filled');
                boxes[i - 1].focus();
                syncHidden();
            }
        } else if (e.key === 'ArrowLeft' && i > 0) {
            boxes[i - 1].focus();
        } else if (e.key === 'ArrowRight' && i < boxes.length - 1) {
            boxes[i + 1].focus();
        }
    });

    box.addEventListener('paste', (e) => {
        e.preventDefault();
        const pasted = (e.clipboardData || window.clipboardData).getData('text').replace(/[^0-9]/g, '');
        pasted.split('').slice(0, 6).forEach((char, idx) => {
            if (boxes[idx]) {
                boxes[idx].value = char;
                boxes[idx].classList.add('filled');
            }
        });
        syncHidden();
        const next = Math.min(pasted.length, 5);
        boxes[next].focus();
        if (isComplete() && !EXPIRED && ATTEMPTS_LEFT > 0) {
            setTimeout(() => form.requestSubmit(), 180);
        }
    });
});

// Auto-focus first box
if (!EXPIRED && ATTEMPTS_LEFT > 0) {
    boxes[0].focus();
}

// Shake on error
<?php if ($error && strpos($error, 'Incorrect') !== false): ?>
boxes.forEach(b => b.classList.add('error-shake'));
setTimeout(() => boxes.forEach(b => b.classList.remove('error-shake')), 500);
<?php endif; ?>

// ── Countdown Timer ────────────────────────────────────────
const timerEl        = document.getElementById('countdownTimer');
const resendSection  = document.getElementById('resendSection');
const resendCDSection= document.getElementById('resendCountdownSection');
const resendTimerEl  = document.getElementById('resendTimer');

function pad(n) { return String(n).padStart(2, '0'); }

let clientNow    = Math.floor(Date.now() / 1000);
let elapsed      = clientNow - OTP_ISSUE_TIME;
let remaining    = Math.max(0, OTP_EXPIRY - elapsed);
let resendRemaining = Math.max(0, RESEND_COOLDOWN - elapsed);

function updateTimer() {
    // 1. Handle main OTP expiry timer
    if (EXPIRED || remaining <= 0) {
        if (timerEl) {
            timerEl.textContent = '0:00';
            timerEl.classList.add('urgent');
        }
        if (verifyBtn) verifyBtn.disabled = true;
    } else {
        const m = Math.floor(remaining / 60);
        const s = remaining % 60;
        if (timerEl) {
            timerEl.textContent = `${m}:${pad(s)}`;
            timerEl.classList.toggle('urgent', remaining <= 60);
        }
        remaining--;
    }

    // 2. Handle Resend cooldown timer
    if (EXPIRED || ATTEMPTS_LEFT <= 0 || resendRemaining <= 0) {
        if (resendSection)   resendSection.classList.remove('hidden');
        if (resendCDSection) resendCDSection.classList.add('hidden');
    } else {
        if (resendTimerEl) {
            resendTimerEl.textContent = resendRemaining;
        }
        resendRemaining--;
    }
    
    if ((EXPIRED || remaining <= 0) && resendRemaining <= 0) {
        clearInterval(timerInterval);
    }
}

updateTimer();
const timerInterval = setInterval(updateTimer, 1000);

// ── Verify button enable/disable ───────────────────────────
form.addEventListener('submit', (e) => {
    if (!isComplete()) {
        e.preventDefault();
        boxes.forEach(b => b.classList.add('error-shake'));
        setTimeout(() => boxes.forEach(b => b.classList.remove('error-shake')), 500);
        boxes[0].focus();
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
