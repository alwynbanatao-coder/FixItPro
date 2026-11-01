<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/upload_helper.php';
redirectIfLoggedIn();

if (($target = safeAuthRedirect($_GET['redirect'] ?? null)) !== null) $_SESSION['redirect_after_login'] = $target;

$pdo        = getDB();
$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();
$error      = '';
$selectedRole = is_string($_GET['role'] ?? null) && in_array($_GET['role'], ['customer','worker'], true) ? $_GET['role'] : 'customer';

function isValidFullName($name) {
    $trimmed = trim((string)$name);
    if ($trimmed === '') return false;
    if (preg_match('/\s+/', $trimmed) === 0) return false;
    return preg_match('/^[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+(?:\s+[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+)+$/u', $trimmed) === 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $name         = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
    $email        = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $phone        = is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '';
    $password     = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirm      = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    $selectedRole = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';

    if (!$name || !isValidFullName($name)) {
        $error = 'Please enter your full name (first and last name).';
    } elseif (!$email || !$password || !$confirm) {
        $error = 'Please fill in all required fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (mb_strlen($name)>100 || strlen($email)>150 || mb_strlen($phone)>20) {
        $error = 'Name, email or phone exceeds the supported length.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } elseif (!in_array($selectedRole, ['customer', 'worker'])) {
        $error = 'Invalid role selected.';
    } else {
        // Check for duplicate email before generating OTP
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $error = 'An account with this email already exists.';
        } else {
            $pending = $_SESSION['pending_register'] ?? null;
            if (is_array($pending) && ($pending['email'] ?? '') === $email && ($pending['role'] ?? '') === $selectedRole && password_verify($password, (string)($pending['password'] ?? '')) && isset($_SESSION['login_otp'])) redirect('/verify_otp.php');
            // ── Validate and store uploaded ID document securely ──
            $idDocumentPath = null;
            $uploadRecovery = null;
            if ($selectedRole === 'worker') {
                try {
                    if (!is_array($_FILES['id_document'] ?? null)) throw new DomainException('Choose a government ID document to continue.');
                    inspectSecureUpload($_FILES['id_document'], ['image/jpeg', 'image/png', 'application/pdf']);
                    $uploadRecovery = new ProfileUploadRecovery('registration');
                    $idDocumentPath = $uploadRecovery->save($_FILES['id_document'], 'verifications', ['image/jpeg', 'image/png', 'application/pdf']);
                    $uploadRecovery->finish('awaiting_verification');
                } catch (Throwable $e) {
                    if ($uploadRecovery) $uploadRecovery->finish('failed_retained');
                    $error = $e instanceof DomainException || ($e instanceof RuntimeException && !$e instanceof PDOException) ? $e->getMessage() : 'Could not save your document. Please try again.';
                }
            }

            if (!$error) {
                // ── Store pending registration data & generate OTP ──────────────
                $pendingRegistration = [
                    'name'             => $name,
                    'email'            => $email,
                    'phone'            => $phone,
                    'password'         => password_hash($password, PASSWORD_DEFAULT),
                    'role'             => $selectedRole,
                    'id_document_path' => $idDocumentPath,
                    'upload_recovery'  => $uploadRecovery ? $uploadRecovery->id : null,
                ];
            try {
                beginAuthOtp($pendingRegistration, 'register');
                redirect('/verify_otp.php');
            } catch (Throwable $exception) {
                if ($uploadRecovery) $uploadRecovery->finish('challenge_failed_retained');
                $error = $exception instanceof DomainException ? $exception->getMessage() : 'Could not start registration. Please try again.';
                if (!$exception instanceof DomainException) error_log('Registration challenge could not be prepared.');
            }
            }
        }
    }
}

$pageTitle = 'Create Account';
include __DIR__ . '/includes/header.php';
?>

<style>
.auth-split {
  display: grid;
  grid-template-columns: 1fr 1.15fr;
  min-height: calc(100vh - 72px);
}
.auth-panel-brand {
  background: var(--gradient-primary);
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  justify-content: center;
  padding: 3.5rem 3.5rem;
  position: relative;
  overflow: hidden;
}
.auth-panel-brand::before {
  content: '';
  position: absolute;
  top: -80px;
  right: -80px;
  width: 320px;
  height: 320px;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.08);
}
.auth-panel-brand::after {
  content: '';
  position: absolute;
  bottom: -100px;
  left: -60px;
  width: 280px;
  height: 280px;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.05);
}
.auth-panel-brand .brand-logo {
  height: 64px;
  width: auto;
  margin-bottom: 2rem;
  filter: brightness(0) invert(1);
}
.auth-panel-brand h2 {
  font-size: clamp(1.65rem, 2.6vw, 2.35rem);
  font-weight: 800;
  color: #fff;
  line-height: 1.25;
  margin-bottom: 0.85rem;
  transition: opacity .2s ease, transform .2s ease;
}
.auth-panel-brand .brand-sub {
  color: rgba(255, 255, 255, 0.85);
  font-size: 1rem;
  line-height: 1.5;
  margin-bottom: 2.25rem;
  max-width: 440px;
  transition: opacity .2s ease;
}
.auth-panel-brand .auth-perks-container {
  display: flex;
  flex-direction: column;
  gap: 1.15rem;
  transition: opacity .25s ease;
}
.auth-feature {
  display: flex;
  align-items: center;
  gap: 0.875rem;
}
.auth-feature-icon {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.18);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  color: #fff;
}
.auth-feature-text {
  color: rgba(255, 255, 255, 0.95);
  font-size: 0.95rem;
  font-weight: 500;
}

/* Form Panel */
.auth-panel-form {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 3rem 2rem;
  background: var(--bg-primary);
  overflow-y: auto;
}
.auth-form-inner {
  width: 100%;
  max-width: 540px;
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-xl);
  padding: 2.25rem 2rem;
  box-shadow: var(--shadow-sm);
}
.mobile-auth-header {
  display: none;
}

/* Interactive Role Cards */
.role-cards-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.875rem;
  margin-bottom: 1.5rem;
}
.role-select-card {
  position: relative;
  border: 2px solid var(--border);
  border-radius: var(--radius-lg);
  padding: 1.1rem 0.875rem;
  background: var(--bg-secondary);
  cursor: pointer;
  transition: all .2s cubic-bezier(0.4, 0, 0.2, 1);
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: 0.35rem;
  user-select: none;
}
.role-select-card:hover {
  border-color: var(--color-primary-muted, #FDBA74);
  transform: translateY(-1px);
}
.role-select-card.active {
  border-color: var(--color-primary);
  background: var(--color-primary-subtle);
  box-shadow: 0 4px 12px rgba(234, 88, 12, 0.12);
}
.role-select-card .role-icon-box {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  border-radius: 10px;
  background: var(--bg-card);
  color: var(--text-secondary);
  margin-bottom: 0.25rem;
  transition: all .2s;
  border: 1px solid var(--border);
}
.role-select-card.active .role-icon-box {
  background: var(--color-primary);
  color: #fff;
  border-color: var(--color-primary);
}
.role-select-card .role-title {
  font-size: 0.925rem;
  font-weight: 700;
  color: var(--text-primary);
}
.role-select-card .role-desc {
  font-size: 0.775rem;
  color: var(--text-muted);
}
.role-check-badge {
  position: absolute;
  top: 8px;
  right: 8px;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: var(--color-primary);
  color: #fff;
  display: none;
  align-items: center;
  justify-content: center;
}
.role-select-card.active .role-check-badge {
  display: flex;
}

/* Modern Input Groups with SVG icons */
.input-with-icon-wrap {
  position: relative;
  display: flex;
  align-items: center;
}
.input-icon-prefix {
  position: absolute;
  left: 14px;
  color: var(--text-muted);
  pointer-events: none;
  display: flex;
  align-items: center;
}
.input-with-icon {
  padding-left: 42px !important;
}
.password-toggle-btn {
  position: absolute;
  right: 12px;
  background: none;
  border: none;
  color: var(--text-muted);
  cursor: pointer;
  padding: 4px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 4px;
  transition: color .15s;
}
.password-toggle-btn:hover {
  color: var(--text-primary);
}

/* Password Strength Meter */
.pwd-meter-wrap {
  margin-top: 0.45rem;
}
.pwd-meter-bars {
  display: flex;
  gap: 4px;
  height: 4px;
  margin-bottom: 0.25rem;
}
.pwd-meter-bar {
  flex: 1;
  border-radius: 2px;
  background: var(--border);
  transition: background .25s ease;
}
.pwd-meter-label {
  font-size: 0.75rem;
  color: var(--text-muted);
  display: flex;
  justify-content: space-between;
}

/* Worker ID Dropzone */
.upload-dropzone {
  border: 2px dashed var(--border);
  border-radius: var(--radius-lg);
  padding: 1.25rem 1rem;
  background: var(--bg-secondary);
  text-align: center;
  cursor: pointer;
  transition: all .2s;
  position: relative;
}
.upload-dropzone:hover, .upload-dropzone.dragover {
  border-color: var(--color-primary);
  background: var(--color-primary-subtle);
}
.dropzone-file-preview {
  display: none;
  align-items: center;
  justify-content: space-between;
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-md);
  padding: 0.65rem 0.85rem;
  margin-top: 0.75rem;
}

@media(max-width: 900px) {
  .auth-split {
    grid-template-columns: 1fr;
  }
  .auth-panel-brand {
    display: none;
  }
  .mobile-auth-header {
    display: flex;
    flex-direction: column;
    align-items: center;
    margin-bottom: 1.5rem;
    text-align: center;
  }
  .auth-panel-form {
    padding: 2rem 1.25rem 3rem;
  }
  .auth-form-inner {
    border: 1px solid var(--border);
    box-shadow: var(--shadow-sm);
    padding: 1.75rem 1.25rem;
  }
}
@media(max-width: 480px) {
  .role-cards-grid {
    grid-template-columns: 1fr;
  }
  .auth-form-inner {
    border: none;
    box-shadow: none;
    padding: 1rem 0.25rem;
    background: transparent;
  }
  .auth-panel-form {
    padding: 1.5rem 0.75rem 2.5rem;
  }
}
</style>

<div class="auth-split">
  <!-- ── Left Brand Panel ── -->
  <div class="auth-panel-brand">
    <a href="<?= BASE_URL ?>/" style="display:inline-block">
      <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" class="brand-logo">
    </a>

    <!-- Dynamic Headlines -->
    <div id="brandHeaderCustomer">
      <h2>Hire trusted skilled<br>pros in Bacolod.</h2>
      <p class="brand-sub">Find verified electricians, plumbers, carpenters, and cleaners with transparent hourly pricing and instant booking.</p>
    </div>

    <div id="brandHeaderWorker" style="display:none">
      <h2>Grow your service<br>business in Bacolod.</h2>
      <p class="brand-sub">Join hundreds of skilled independent workers. Receive steady customer bookings, manage your schedule, and keep 100% of your earnings.</p>
    </div>

    <!-- Dynamic Hero Perks -->
    <div id="brandPerksCustomer" class="auth-perks-container">
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('checkmark', 18) ?></div>
        <span class="auth-feature-text">Background-checked & ID-verified workers</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('pin', 18) ?></div>
        <span class="auth-feature-text">Live map arrival tracking & real-time updates</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('money', 18) ?></div>
        <span class="auth-feature-text">Transparent rates with cash on service delivery</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('lock', 18) ?></div>
        <span class="auth-feature-text">OTP secured accounts & direct encrypted chat</span>
      </div>
    </div>

    <div id="brandPerksWorker" class="auth-perks-container" style="display:none">
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('zap', 18) ?></div>
        <span class="auth-feature-text">Zero onboarding fees or hidden service cuts</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('users', 18) ?></div>
        <span class="auth-feature-text">Direct bookings from verified Bacolod homeowners</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('calendar', 18) ?></div>
        <span class="auth-feature-text">Total flexibility — toggle online/offline anytime</span>
      </div>
      <div class="auth-feature">
        <div class="auth-feature-icon"><?= svgIcon('shield', 18) ?></div>
        <span class="auth-feature-text">Official verified badge after credential approval</span>
      </div>
    </div>
  </div>

  <!-- ── Right Form Panel ── -->
  <div class="auth-panel-form">
    <div class="auth-form-inner">

      <!-- Mobile Top Brand Header -->
      <div class="mobile-auth-header">
        <a href="<?= BASE_URL ?>/" style="display:inline-block;margin-bottom:0.75rem">
          <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" style="height:48px;width:auto;object-fit:contain">
        </a>
        <h2 style="font-size:1.35rem;font-weight:700;margin-bottom:0.25rem">Join FixItPro Bacolod</h2>
        <p style="font-size:0.875rem;color:var(--text-muted);margin:0">Create your account in under a minute</p>
      </div>

      <!-- Desktop Form Title -->
      <div style="margin-bottom:1.5rem" class="d-none-mobile">
        <h1 style="font-size:1.75rem;font-weight:800;margin-bottom:0.35rem;letter-spacing:-0.02em">Create Your Account</h1>
        <p style="color:var(--text-secondary);font-size:0.925rem;margin:0">Choose how you want to use FixItPro to get started.</p>
      </div>

      <?php if ($error): ?>
      <div class="alert alert-danger" style="margin-bottom:1.25rem"><?= e($error) ?></div>
      <?php endif; ?>

      <!-- ── Role Selector ── -->
      <div class="role-cards-grid" id="roleSelectorGrid">
        <div class="role-select-card <?= $selectedRole === 'customer' ? 'active' : '' ?>" id="cardRoleCustomer" onclick="selectAccountRole('customer')">
          <div class="role-check-badge"><?= svgIcon('checkmark', 12) ?></div>
          <div class="role-icon-box"><?= svgIcon('user', 22) ?></div>
          <div class="role-title">I Need a Service</div>
          <div class="role-desc">Book vetted local pros</div>
        </div>

        <div class="role-select-card <?= $selectedRole === 'worker' ? 'active' : '' ?>" id="cardRoleWorker" onclick="selectAccountRole('worker')">
          <div class="role-check-badge"><?= svgIcon('checkmark', 12) ?></div>
          <div class="role-icon-box"><?= svgIcon('wrench', 22) ?></div>
          <div class="role-title">I Offer Services</div>
          <div class="role-desc">Earn as a skilled worker</div>
        </div>
      </div>

      <!-- ── Registration Form ── -->
      <form method="POST" action="" enctype="multipart/form-data" data-loading id="registerForm">
        <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
        <input type="hidden" name="role" id="roleInput" value="<?= e($selectedRole) ?>">

        <div class="form-row">
          <div class="form-group">
            <label for="name">Full Name <span style="color:var(--color-danger)">*</span></label>
            <div class="input-with-icon-wrap">
              <span class="input-icon-prefix"><?= svgIcon('user', 18) ?></span>
              <input id="name" type="text" name="name" class="form-control input-with-icon"
                     placeholder="e.g. Juan dela Cruz" required value="<?= e(is_string($_POST['name'] ?? null) ? $_POST['name'] : '') ?>" autocomplete="name">
            </div>
          </div>
          <div class="form-group">
            <label for="phone">Phone Number</label>
            <div class="input-with-icon-wrap">
              <span class="input-icon-prefix"><?= svgIcon('phone', 18) ?></span>
              <input id="phone" type="tel" name="phone" class="form-control input-with-icon"
                     placeholder="09171234567" value="<?= e(is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '') ?>" autocomplete="tel">
            </div>
          </div>
        </div>

        <div class="form-group">
          <label for="email">Email Address <span style="color:var(--color-danger)">*</span></label>
          <div class="input-with-icon-wrap">
            <span class="input-icon-prefix"><?= svgIcon('mail', 18) ?></span>
            <input id="email" type="email" name="email" class="form-control input-with-icon"
                   placeholder="you@example.com" required value="<?= e(is_string($_POST['email'] ?? null) ? $_POST['email'] : '') ?>" autocomplete="email">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="password">Password <span style="color:var(--color-danger)">*</span></label>
            <div class="input-with-icon-wrap">
              <span class="input-icon-prefix"><?= svgIcon('lock', 18) ?></span>
              <input id="password" type="password" name="password" class="form-control input-with-icon"
                     placeholder="Min. 8 characters" minlength="8" required autocomplete="new-password">
              <button type="button" class="password-toggle-btn" onclick="togglePasswordVisibility('password', this)" title="Show/Hide Password" aria-label="Toggle password visibility">
                <?= svgIcon('eye', 18) ?>
              </button>
            </div>
            <!-- Password Strength Bar -->
            <div class="pwd-meter-wrap" id="pwdMeterWrap" style="display:none">
              <div class="pwd-meter-bars">
                <div class="pwd-meter-bar" id="pwdBar1"></div>
                <div class="pwd-meter-bar" id="pwdBar2"></div>
                <div class="pwd-meter-bar" id="pwdBar3"></div>
                <div class="pwd-meter-bar" id="pwdBar4"></div>
              </div>
              <div class="pwd-meter-label">
                <span>Strength: <strong id="pwdStrengthText" style="color:var(--text-muted)">Too short</strong></span>
                <span id="pwdLengthText">0 chars</span>
              </div>
            </div>
          </div>

          <div class="form-group">
            <label for="confirm_password">Confirm Password <span style="color:var(--color-danger)">*</span></label>
            <div class="input-with-icon-wrap">
              <span class="input-icon-prefix"><?= svgIcon('lock', 18) ?></span>
              <input id="confirm_password" type="password" name="confirm_password" class="form-control input-with-icon"
                     placeholder="Repeat password" required autocomplete="new-password">
              <button type="button" class="password-toggle-btn" onclick="togglePasswordVisibility('confirm_password', this)" title="Show/Hide Password" aria-label="Toggle confirm password visibility">
                <?= svgIcon('eye', 18) ?>
              </button>
            </div>
            <div id="pwdMatchFeedback" style="font-size:0.75rem;margin-top:0.35rem;display:none;"></div>
          </div>
        </div>

        <!-- ── Worker ID / Certificate Upload Dropzone ── -->
        <div id="workerFields" style="display: <?= $selectedRole === 'worker' ? 'block' : 'none' ?>; margin-bottom: 1.25rem;">
          <div class="form-group" style="margin-bottom:0.5rem">
            <label style="display:flex;align-items:center;justify-content:space-between">
              <span>Government ID or Professional Certificate <span style="color:var(--color-danger)">*</span></span>
              <span style="font-size:0.75rem;color:var(--text-muted)">Required for Workers</span>
            </label>

            <div class="upload-dropzone" id="uploadDropzone" onclick="document.getElementById('id_document').click()">
              <input id="id_document" type="file" name="id_document" accept=".jpg,.jpeg,.png,.pdf" <?= $selectedRole === 'worker' ? 'required' : '' ?> style="display:none" onchange="handleFileSelect(this)">
              <div style="color:var(--color-primary);margin-bottom:0.35rem">
                <?= svgIcon('upload', 32) ?>
              </div>
              <div style="font-weight:600;font-size:0.9rem;color:var(--text-primary);margin-bottom:0.25rem">
                Click to upload or drag & drop document
              </div>
              <div style="font-size:0.775rem;color:var(--text-muted)">
                Accepted formats: <span style="font-weight:600;color:var(--text-secondary)">JPG, PNG, PDF</span> (Max 10MB)
              </div>
            </div>

            <!-- Selected File Preview Chip -->
            <div class="dropzone-file-preview" id="dropzonePreview">
              <div style="display:flex;align-items:center;gap:0.6rem;overflow:hidden">
                <span style="color:var(--color-primary)"><?= svgIcon('document', 20) ?></span>
                <div style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                  <div id="previewFileName" style="font-weight:600;font-size:0.85rem;color:var(--text-primary);overflow:hidden;text-overflow:ellipsis"></div>
                  <div id="previewFileSize" style="font-size:0.75rem;color:var(--text-muted)"></div>
                </div>
              </div>
              <button type="button" onclick="clearSelectedFile(event)" style="background:none;border:none;color:var(--color-danger);cursor:pointer;padding:4px;display:flex;align-items:center" title="Remove file">
                <?= svgIcon('x-mark', 18) ?>
              </button>
            </div>
            <small class="form-text" style="color:var(--text-muted);font-size:0.775rem;margin-top:0.35rem;display:block">
              Your credentials are kept encrypted and reviewed solely by our admin team for verification.
            </small>
          </div>
        </div>

        <button type="submit" class="btn btn-primary btn-full btn-lg mt-2" id="createAccountBtn" style="font-weight:700">
          Create Account
        </button>
      </form>

      <!-- ── Social Login & Sign In Link ── -->
      <div style="display:flex;align-items:center;margin:1.5rem 0">
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
        <span style="padding:0 1rem;color:var(--text-muted);font-size:.8rem;font-weight:600">OR CONTINUE WITH</span>
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
      </div>

      <a href="<?= BASE_URL ?>/google_login.php" style="display:flex;align-items:center;justify-content:center;gap:.75rem;width:100%;padding:.85rem;border:1px solid var(--border);border-radius:var(--radius-md);background:var(--bg-secondary);color:var(--text-primary);text-decoration:none;font-weight:600;font-size:0.925rem;transition:all .2s;margin-bottom:1.5rem" onmouseover="this.style.background='var(--border)'" onmouseout="this.style.background='var(--bg-secondary)'">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 48 48"><path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8c-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C12.955 4 4 12.955 4 24s8.955 20 20 20s20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z"/><path fill="#FF3D00" d="m6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4C16.318 4 9.656 8.337 6.306 14.691z"/><path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.409-5.192l-6.19-5.238A11.91 11.91 0 0 1 24 36c-5.222 0-9.654-3.343-11.303-8l-6.571 4.819C9.656 39.663 16.318 44 24 44z"/><path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303a12.04 12.04 0 0 1-4.087 5.571l.003-.002l6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z"/></svg>
        Sign in with Google
      </a>

      <p class="text-center" style="font-size:.875rem;color:var(--text-secondary);margin:0">
        Already have an account? <a href="<?= BASE_URL ?>/login.php" style="font-weight:700;color:var(--color-primary)">Sign in &rarr;</a>
      </p>

    </div>
  </div>
</div>

<script>
// Role Selection Switcher
function selectAccountRole(role) {
  const roleInput = document.getElementById('roleInput');
  const cardCustomer = document.getElementById('cardRoleCustomer');
  const cardWorker = document.getElementById('cardRoleWorker');
  const workerFields = document.getElementById('workerFields');
  const idDocInput = document.getElementById('id_document');

  // Brand panel dynamic elements
  const headerCustomer = document.getElementById('brandHeaderCustomer');
  const headerWorker = document.getElementById('brandHeaderWorker');
  const perksCustomer = document.getElementById('brandPerksCustomer');
  const perksWorker = document.getElementById('brandPerksWorker');

  roleInput.value = role;

  if (role === 'worker') {
    cardCustomer.classList.remove('active');
    cardWorker.classList.add('active');
    workerFields.style.display = 'block';
    idDocInput.required = true;

    // Switch Brand Panel
    if (headerCustomer && headerWorker) {
      headerCustomer.style.display = 'none';
      headerWorker.style.display = 'block';
    }
    if (perksCustomer && perksWorker) {
      perksCustomer.style.display = 'none';
      perksWorker.style.display = 'flex';
    }
  } else {
    cardWorker.classList.remove('active');
    cardCustomer.classList.add('active');
    workerFields.style.display = 'none';
    idDocInput.required = false;

    // Switch Brand Panel
    if (headerCustomer && headerWorker) {
      headerWorker.style.display = 'none';
      headerCustomer.style.display = 'block';
    }
    if (perksCustomer && perksWorker) {
      perksWorker.style.display = 'none';
      perksCustomer.style.display = 'flex';
    }
  }
}

// Password Visibility Toggle
function togglePasswordVisibility(fieldId, btn) {
  const input = document.getElementById(fieldId);
  if (!input) return;
  const isPassword = input.type === 'password';
  input.type = isPassword ? 'text' : 'password';
  btn.style.color = isPassword ? 'var(--color-primary)' : 'var(--text-muted)';
}

// Password Strength & Match Validation
const pwdInput = document.getElementById('password');
const confirmPwdInput = document.getElementById('confirm_password');
const pwdMeterWrap = document.getElementById('pwdMeterWrap');
const pwdBar1 = document.getElementById('pwdBar1');
const pwdBar2 = document.getElementById('pwdBar2');
const pwdBar3 = document.getElementById('pwdBar3');
const pwdBar4 = document.getElementById('pwdBar4');
const pwdStrengthText = document.getElementById('pwdStrengthText');
const pwdLengthText = document.getElementById('pwdLengthText');
const pwdMatchFeedback = document.getElementById('pwdMatchFeedback');

if (pwdInput) {
  pwdInput.addEventListener('input', () => {
    const val = pwdInput.value;
    if (!val) {
      pwdMeterWrap.style.display = 'none';
      return;
    }
    pwdMeterWrap.style.display = 'block';
    pwdLengthText.textContent = `${val.length} chars`;

    let score = 0;
    if (val.length >= 8) score++;
    if (val.length >= 12) score++;
    if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score++;
    if (/\d/.test(val) || /[^A-Za-z0-9]/.test(val)) score++;

    const bars = [pwdBar1, pwdBar2, pwdBar3, pwdBar4];
    bars.forEach(b => b.style.background = 'var(--border)');

    if (val.length < 8) {
      pwdBar1.style.background = '#EF4444';
      pwdStrengthText.textContent = 'Too short (min 8)';
      pwdStrengthText.style.color = '#EF4444';
    } else if (score <= 1) {
      pwdBar1.style.background = '#EF4444';
      pwdStrengthText.textContent = 'Weak';
      pwdStrengthText.style.color = '#EF4444';
    } else if (score === 2) {
      pwdBar1.style.background = '#F59E0B';
      pwdBar2.style.background = '#F59E0B';
      pwdStrengthText.textContent = 'Fair';
      pwdStrengthText.style.color = '#F59E0B';
    } else if (score === 3) {
      pwdBar1.style.background = '#3B82F6';
      pwdBar2.style.background = '#3B82F6';
      pwdBar3.style.background = '#3B82F6';
      pwdStrengthText.textContent = 'Good';
      pwdStrengthText.style.color = '#3B82F6';
    } else {
      bars.forEach(b => b.style.background = '#10B981');
      pwdStrengthText.textContent = 'Strong';
      pwdStrengthText.style.color = '#10B981';
    }

    checkPasswordMatch();
  });
}

if (confirmPwdInput) {
  confirmPwdInput.addEventListener('input', checkPasswordMatch);
}

function checkPasswordMatch() {
  if (!confirmPwdInput.value) {
    pwdMatchFeedback.style.display = 'none';
    return;
  }
  pwdMatchFeedback.style.display = 'block';
  if (pwdInput.value === confirmPwdInput.value) {
    pwdMatchFeedback.textContent = 'Passwords match';
    pwdMatchFeedback.style.color = '#10B981';
  } else {
    pwdMatchFeedback.textContent = 'Passwords do not match';
    pwdMatchFeedback.style.color = '#EF4444';
  }
}

// File Drag & Drop + Selection
const dropzone = document.getElementById('uploadDropzone');
const idInput = document.getElementById('id_document');
const preview = document.getElementById('dropzonePreview');
const previewFileName = document.getElementById('previewFileName');
const previewFileSize = document.getElementById('previewFileSize');

if (dropzone) {
  ['dragenter', 'dragover'].forEach(eventName => {
    dropzone.addEventListener(eventName, (e) => {
      e.preventDefault();
      e.stopPropagation();
      dropzone.classList.add('dragover');
    });
  });

  ['dragleave', 'drop'].forEach(eventName => {
    dropzone.addEventListener(eventName, (e) => {
      e.preventDefault();
      e.stopPropagation();
      dropzone.classList.remove('dragover');
    });
  });

  dropzone.addEventListener('drop', (e) => {
    const dt = e.dataTransfer;
    const files = dt.files;
    if (files && files.length > 0) {
      idInput.files = files;
      handleFileSelect(idInput);
    }
  });
}

function handleFileSelect(input) {
  if (input.files && input.files[0]) {
    const file = input.files[0];
    previewFileName.textContent = file.name;
    const sizeKb = (file.size / 1024).toFixed(1);
    const sizeText = file.size > 1048576 ? `${(file.size / 1048576).toFixed(2)} MB` : `${sizeKb} KB`;
    previewFileSize.textContent = sizeText;
    preview.style.display = 'flex';
  } else {
    preview.style.display = 'none';
  }
}

function clearSelectedFile(e) {
  if (e) e.stopPropagation();
  idInput.value = '';
  preview.style.display = 'none';
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', () => {
  const currentRole = document.getElementById('roleInput').value || 'customer';
  selectAccountRole(currentRole);
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
