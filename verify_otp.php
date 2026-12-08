<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/customer_profile.php';
redirectIfLoggedIn();
$mode = $_SESSION['otp_mode'] ?? '';
$subject = $mode === 'register' ? ($_SESSION['pending_register'] ?? null) : ($_SESSION['pending_user'] ?? null);
if (!in_array($mode, ['login','register','email_verify'], true) || !is_array($subject) || !isset($_SESSION['login_otp'], $_SESSION['otp_time'])) {
    clearAuthChallenge();
    flash('info', 'Please start registration or sign-in to request a verification code.');
    redirect('/login.php');
}
if ($mode === 'register' && ($restartReason = pendingRegistrationRestartReason($subject)) !== null) {
    $restartRole = ($subject['role'] ?? null) === 'worker' ? 'worker' : 'customer';
    clearAuthChallenge();
    flash('error', $restartReason);
    redirect('/register.php?role=' . $restartRole);
}
$OTP_EXPIRY=300; $RESEND_COOLDOWN=60; $MAX_ATTEMPTS=3; $error='';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $action=$_POST['action']??'verify';
        if ($action === 'resend') {
            if ($mode !== 'register') currentAuthAccount(getDB(), $subject);
            deliverAuthOtp(null, true);
            flash('success', 'A new code was sent. The previous code is no longer valid.');
            redirect('/verify_otp.php');
        }
        if ($action !== 'verify') throw new DomainException('Invalid verification action.');
        validateAuthOtp($_POST['otp'] ?? null);
        if ($mode === 'register') {
            $user=registerVerifiedAccount(getDB(), $subject);
            loginUser($user);
            if ($user['role'] === ROLE_CUSTOMER) {
                if (customerProfileAddressSchemaReady(getDB())) {
                    $_SESSION['customer_profile_setup_pending'] = true;
                    flash('success', 'Email verified and account created. Complete your customer profile and saved service address before booking.');
                    redirect('/customer/profile.php?setup=1');
                }
                // Keep legacy onboarding operational until the approved additive migration is applied.
                flash('success', 'Email verified and account created. Welcome to FixItPro!');
            } else {
                flash('success', 'Email verified and account created. Complete your worker profile and wait for administrator approval before accepting jobs.');
            }
        } else {
            $user=currentAuthAccount(getDB(), $subject, true);
            loginUser($user);
            flash('success', $mode === 'email_verify' ? 'Your email is verified. Welcome to FixItPro!' : 'Welcome back, '.$user['name'].'!');
        }
        redirectToDashboard();
    } catch (Throwable $exception) {
        $error=$exception instanceof DomainException || $exception instanceof InvalidArgumentException
            ? $exception->getMessage() : 'Could not complete verification. Please try again.';
        if (!$exception instanceof DomainException && !$exception instanceof InvalidArgumentException) error_log('Account verification transaction failed.');
    }
}
$elapsed=max(0,time()-(int)$_SESSION['otp_time']);
$expired=$elapsed >= $OTP_EXPIRY;
$attemptsUsed=(int)($_SESSION['otp_attempts']??0);
$attemptsLeft=max(0,$MAX_ATTEMPTS-$attemptsUsed);
$resendAvailable=$elapsed >= $RESEND_COOLDOWN && (int)($_SESSION['otp_resend_count']??0)<5;
// ── View vars ───────────────────────────────────────────────────
if ($mode !== 'register') {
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
$modeLabel    = $mode === 'register' ? 'Create Account' : ($mode === 'email_verify' ? 'Verify Email' : 'Sign In');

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
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: .55rem;
    justify-content: center;
}
.otp-box {
    width: 100%;
    max-width: 52px;
    min-width: 0;
    padding: 0;
    justify-self: center;
    height: 64px;
    text-align: center;
    font-size: 1.6rem;
    font-weight: 700;
    font-family: var(--font-mono);
    font-variant-numeric: tabular-nums;
    border-radius: var(--radius-md);
    border: 2px solid var(--border);
    background: var(--bg-card);
    color: var(--text-primary);
    outline: none;
    transition: border-color .2s, box-shadow .2s;
    -webkit-appearance: none;
    appearance: none;
}
.otp-box:focus {
    border-color: var(--color-primary);
    box-shadow: var(--focus-ring);
}
.otp-box.filled {
    border-color: var(--color-primary);
    background: var(--color-primary-subtle);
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

<main class="otp-wrapper" id="main-content" tabindex="-1">
  <div class="hero-bg" style="position:fixed">
    <div class="hero-orb hero-orb-1" style="opacity:.06"></div>
    <div class="hero-orb hero-orb-2" style="opacity:.06"></div>
    <div class="hero-orb hero-orb-3" style="opacity:.04"></div>
  </div>

  <aside class="otp-brand" aria-label="Verification guidance">
    <a href="<?= BASE_URL ?>/"><img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" class="brand-logo"></a>
    <h2>Secure your FixItPro account.</h2>
    <p>Enter the code sent to your email. Keep it private and complete verification before continuing.</p>
  </aside>
  <div class="otp-container animate-up">

    <!-- Logo + Heading -->
    <div class="text-center mb-3">
      <a href="<?= BASE_URL ?>/" class="nav-logo" style="display:inline-flex;justify-content:center;margin-bottom:1.25rem">
        <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" style="height:72px;width:auto;object-fit:contain">
      </a>
      <div class="text-center" style="margin-bottom:.75rem">
        <span class="mode-badge <?= $mode ?>-mode" style="display:inline-flex;align-items:center;gap:.35rem;">
          <?= $mode === 'register' ? svgIcon('user', 14) . ' Registration' : svgIcon('lock', 14) . ($mode === 'email_verify' ? ' Email' : ' Login') ?>
          Verification
        </span>
      </div>
      <h1 style="font-size:1.6rem;margin-bottom:.375rem"><?= $mode === 'login' ? 'Two-Step Verification' : 'Verify Your Email' ?></h1>
    </div>

    <!-- Error -->
    <?php if ($error): ?>
    <div class="alert alert-danger alert-persistent" id="errAlert" style="margin-bottom:1rem">
      <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <?= e($error) ?>
    </div>
    <?php endif; ?>

    <div class="alert alert-info alert-persistent" style="margin-bottom:1.25rem;display:flex;gap:.75rem;align-items:center">
      <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
      <span>We sent a 6-digit code to <strong><?= e($maskedEmail) ?></strong><?= $isDemoForwarded ? ' (forwarded to <strong>' . e($maskedDestination) . '</strong>)' : '' ?>. Enter it below.</span>
    </div>

    <!-- Card -->
    <div class="card">

      <!-- 6-box OTP input -->
      <div class="otp-input-section">
        <label class="otp-input-label" for="otp-0">Enter your six-digit code</label>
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

        <button type="submit" class="btn btn-primary btn-full btn-lg" id="verifyBtn"
          <?= ($expired || $attemptsLeft <= 0) ? 'disabled' : '' ?>>
          <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="margin-right:.5rem"><path d="M20 6L9 17l-5-5"/></svg>
          <?= $mode === 'email_verify' ? 'Verify Email' : ($mode === 'register' ? 'Verify &amp; Create Account' : 'Verify &amp; Sign In') ?>
        </button>
      </form>

      <!-- Resend -->
      <div class="resend-section <?= !$resendAvailable ? 'hidden' : '' ?>" id="resendSection">
        <form method="POST" action="" id="resendForm" style="display:inline">
          <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
          <input type="hidden" name="action"     value="resend">
          Didn't receive it?
          <button type="submit" class="resend-btn" id="resendBtn" <?= (int)($_SESSION['otp_resend_count'] ?? 0)>=5?'disabled':'' ?>>Send a new code</button>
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
</main>

<script>
// ── Configuration ──────────────────────────────────────────
const OTP_EXPIRY    = <?= $OTP_EXPIRY ?>;
const RESEND_COOLDOWN = <?= $RESEND_COOLDOWN ?>;
const SERVER_TIME   = <?= time() ?>;
const OTP_ISSUE_TIME= <?= (int)($_SESSION['otp_time'] ?? time()) ?>;
const EXPIRED       = <?= $expired ? 'true' : 'false' ?>;
const ATTEMPTS_LEFT = <?= $attemptsLeft ?>;
const MAX_ATTEMPTS  = <?= $MAX_ATTEMPTS ?>;
const RESENDS_LEFT = <?= max(0,5-(int)($_SESSION['otp_resend_count']??0)) ?>;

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

const clockAnchor=performance.now();
const serverElapsed=Math.max(0,SERVER_TIME-OTP_ISSUE_TIME);
let remaining=Math.max(0,OTP_EXPIRY-serverElapsed);
let timerInterval=null;

function updateTimer() {
    const elapsed=serverElapsed+Math.floor((performance.now()-clockAnchor)/1000);
    remaining=Math.max(0,OTP_EXPIRY-elapsed);
    const resendRemaining=Math.max(0,RESEND_COOLDOWN-elapsed);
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
    }

    // 2. Handle Resend cooldown timer
    if (resendRemaining <= 0 && RESENDS_LEFT > 0) {
        if (resendSection)   resendSection.classList.remove('hidden');
        if (resendCDSection) resendCDSection.classList.add('hidden');
    } else {
        if (resendTimerEl) {
            resendTimerEl.textContent = resendRemaining;
        }
        if(RESENDS_LEFT<=0 && resendCDSection) resendCDSection.textContent='Resend limit reached. Wait 15 minutes, then restart registration or sign-in.';
    }
    
    if ((EXPIRED || remaining <= 0) && resendRemaining <= 0) {
        clearInterval(timerInterval);
    }
}

updateTimer();
timerInterval = setInterval(updateTimer, 1000);

// ── Verify button enable/disable ───────────────────────────
let otpSubmitting=false;
form.addEventListener('submit', (e) => {
    if(otpSubmitting || EXPIRED || remaining<=0 || ATTEMPTS_LEFT<=0){e.preventDefault();return;}
    if (!isComplete()) {
        e.preventDefault();
        boxes.forEach(b => b.classList.add('error-shake'));
        setTimeout(() => boxes.forEach(b => b.classList.remove('error-shake')), 500);
        boxes[0].focus();
    } else {
        otpSubmitting=true;verifyBtn.disabled=true;verifyBtn.textContent='Verifying…';
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
