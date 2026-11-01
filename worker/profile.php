<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/upload_helper.php';
require_once __DIR__ . '/../includes/account_deletion.php';
require_once __DIR__ . '/../includes/numeric_validation.php';
require_once __DIR__ . '/../includes/classes/BookingPricing.php';
requireLogin(ROLE_WORKER);
$user = getCurrentUser();
$pdo  = getDB();
$wp   = getCurrentWorkerProfile();

$pendingDeletionRequest = null;
try {
    $deletionRequestStmt = $pdo->prepare("
        SELECT id, requested_at
        FROM account_deletion_requests
        WHERE user_id=? AND status='pending'
        ORDER BY id DESC
        LIMIT 1
    ");
    $deletionRequestStmt->execute([(int)$user['id']]);
    $pendingDeletionRequest = $deletionRequestStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) {
    error_log('Account deletion request lookup error: ' . $e->getMessage());
    $pendingDeletionRequest = null;
}

$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();
$myServices = $pdo->prepare('SELECT category_id FROM worker_services WHERE worker_id=?');
$myServices->execute([$wp['id']]);
$myServiceIds = array_column($myServices->fetchAll(), 'category_id');

$reviewBreakdown = $pdo->prepare('SELECT AVG(punctuality_rating) AS punctuality, AVG(quality_rating) AS quality, AVG(communication_rating) AS communication FROM reviews WHERE worker_id=? AND is_hidden=0');
$reviewBreakdown->execute([$user['id']]);
$reviewBreakdown = $reviewBreakdown->fetch();

function getRateRangeForSelectedCategories(array $selectedCats, array $categories): array {
    $limits = [];
    foreach ($categories as $cat) {
        if (in_array((int)$cat['id'], $selectedCats, true)) {
            $min = (float)($cat['suggested_min_rate'] ?? 0);
            $max = (float)($cat['suggested_max_rate'] ?? 0);
            if ($min > 0 || $max > 0) {
                $limits[] = ['min' => $min, 'max' => $max];
            }
        }
    }

    if (!$limits) {
        return ['min' => 0.0, 'max' => 0.0];
    }

    $minRate = min(array_map(fn($limit) => $limit['min'], $limits));
    $maxRate = max(array_map(fn($limit) => $limit['max'], $limits));
    return ['min' => $minRate, 'max' => $maxRate];
}

// Fetch portfolio images from the moderation-approved table.
$stmt = $pdo->prepare("SELECT * FROM portfolio_images WHERE worker_id=? AND status <> 'archived' ORDER BY created_at DESC");
$stmt->execute([$wp['id']]);
$portfolioImages = $stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_account_deletion') {
  verifyCsrf();
  try {
    $requestId = submitAccountDeletionRequest($pdo, (int)$user['id']);
    flash('success', 'Your account deletion request #' . $requestId . ' was sent to the administrator for review.');
  } catch (Throwable $exception) {
    error_log('Account deletion request failed: ' . $exception->getMessage());
    flash('error', 'We could not submit your request. Please try again or contact support.');
  }
  redirect('/worker/profile.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'archive_portfolio') {
  verifyCsrf();
  $imgId = (int)($_POST['id'] ?? 0);
  $archiveStmt = $pdo->prepare("UPDATE portfolio_images SET status='archived' WHERE id=? AND worker_id=? AND status <> 'archived'");
  $archiveStmt->execute([$imgId, $wp['id']]);
  flash('success', 'Image archived from your portfolio.');
  redirect('/worker/profile.php');
}

$error = ''; $success = '';

function isValidFullName($name) {
    $trimmed = trim((string)$name);
    if ($trimmed === '') return false;
    if (preg_match('/\s+/', $trimmed) === 0) return false;
    return preg_match('/^[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+(?:\s+[A-Za-zÀ-ÖØ-öø-ÿ\'’.-]+)+$/u', $trimmed) === 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $name         = trim($_POST['name'] ?? '');
    $bio          = trim($_POST['bio'] ?? '');
    $numericError = '';
    try {
        $numeric = validateWorkerNumericFields($_POST);
        $minimumBilling = BookingPricing::minimumDuration($_POST['minimum_billable_hours'] ?? ($wp['minimum_billable_hours'] ?? 1));
    } catch (InvalidArgumentException $exception) {
        $numericError = $exception->getMessage();
    }
    $hourly_rate = $numeric['hourly_rate'] ?? 0;
    $service_radius = $numeric['service_radius_km'] ?? 10;
    $phone        = trim($_POST['phone'] ?? '');
    $address      = trim($_POST['address'] ?? '');
    $serviceLatRaw = trim($_POST['service_lat'] ?? '');
    $serviceLngRaw = trim($_POST['service_lng'] ?? '');
    $serviceLat = $serviceLatRaw === '' ? null : (float)$serviceLatRaw;
    $serviceLng = $serviceLngRaw === '' ? null : (float)$serviceLngRaw;
    $acceptsAdvance = isset($_POST['accepts_advance_booking']) ? 1 : 0;
    $selectedCats = array_values(array_unique(array_map('intval', $_POST['services'] ?? [])));
    $primarySkill = isset($_POST['primary_skill']) ? (int)$_POST['primary_skill'] : 0;

    if ($numericError !== '') {
        $error = $numericError;
    } elseif (!isValidFullName($name)) {
        $error = 'Please enter your full name (first and last name).';
    } elseif (($serviceLat === null) !== ($serviceLng === null)) {
      $error = 'Enter both saved service-location coordinates, or leave both blank.';
    } elseif ($serviceLat !== null && function_exists('isWithinBacolodBoundary') && !isWithinBacolodBoundary($serviceLat, $serviceLng)) {
      $error = 'Your saved service location must be within Bacolod City.';
    } else {
        if ($primarySkill && !in_array($primarySkill, $selectedCats, true)) {
            array_unshift($selectedCats, $primarySkill);
        }
        $selectedCats = array_values(array_unique(array_map('intval', $selectedCats)));

        if (!(int)$user['is_verified'] && $selectedCats) {
            $rateLimits = getRateRangeForSelectedCategories($selectedCats, $categories);
            if ($rateLimits['max'] > 0) {
                $hourly_rate = max((float)$rateLimits['min'], min((float)$hourly_rate, (float)$rateLimits['max']));
            }
        }

        if (!(int)$user['is_verified'] && $hourly_rate > NONVERIFIED_MAX_HOURLY_RATE) {
          $hourly_rate = NONVERIFIED_MAX_HOURLY_RATE;
          flash('success', 'Unverified workers are capped at ₱' . number_format(NONVERIFIED_MAX_HOURLY_RATE, 0) . '/hr. Full pricing control unlocks after verification.');
        }

        $experience_years = $numeric['experience_years'];
        $certifications = trim($_POST['certifications'] ?? '');

        $pdo->prepare('UPDATE users SET name=?, phone=?,address=? WHERE id=?')->execute([$name,$phone,$address,$user['id']]);
        $pdo->prepare('UPDATE worker_profiles SET bio=?,hourly_rate=?,minimum_billable_hours=?,service_radius_km=?,experience_years=?,certifications=?,service_lat=?,service_lng=?,accepts_advance_booking=? WHERE user_id=?')
          ->execute([$bio,$hourly_rate,$minimumBilling,$service_radius,$experience_years,$certifications,$serviceLat,$serviceLng,$acceptsAdvance,$user['id']]);

        // Handle password update if provided
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        
        if ($newPassword) {
            if (!$currentPassword) {
                $error = 'Please enter your current password to set a new one.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'New passwords do not match.';
            } elseif (strlen($newPassword) < 6) {
                $error = 'New password must be at least 6 characters.';
            } else {
                $stmt = $pdo->prepare('SELECT password FROM users WHERE id=?');
                $stmt->execute([$user['id']]);
                $dbPass = $stmt->fetchColumn();
                
                if (!password_verify($currentPassword, $dbPass)) {
                    $error = 'Current password is incorrect.';
                } else {
                    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                    $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([$hash, $user['id']]);
                    revokeTrustedDeviceToken((int)$user['id']);
                    // Handled gracefully below
                }
            }
        }

        // Update services
        $pdo->prepare('DELETE FROM worker_services WHERE worker_id=?')->execute([$wp['id']]);
        foreach ($selectedCats as $catId) {
            $pdo->prepare('INSERT IGNORE INTO worker_services (worker_id,category_id) VALUES (?,?)')->execute([$wp['id'],(int)$catId]);
        }
    }
    
    // Handle Portfolio Uploads
    if (!$error && isset($_FILES['portfolio_images']) && !empty($_FILES['portfolio_images']['name'][0])) {
        $files = $_FILES['portfolio_images'];
        for ($i = 0; $i < count($files['name']); $i++) {
            if ($files['error'][$i] === UPLOAD_ERR_OK) {
                $singleFile = [
                    'name'     => $files['name'][$i],
                    'type'     => $files['type'][$i] ?? '',
                    'tmp_name' => $files['tmp_name'][$i],
                    'error'    => $files['error'][$i],
                    'size'     => $files['size'][$i],
                ];
                try {
                    $savedPath = handleSecureUpload($singleFile, 'portfolio', ['image/jpeg', 'image/png', 'image/webp']);
                    $pdo->prepare('INSERT INTO portfolio_images (worker_id, file_path, status) VALUES (?, ?, "pending")')
                        ->execute([$wp['id'], $savedPath]);
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                    break;
                }
            }
        }
    }

    if (!$error) {
        $success = 'Profile updated successfully.';
    }
    $wp = getCurrentWorkerProfile();
    $user = getCurrentUser();
    $myServiceIds = $selectedCats;
    if ($primarySkill && in_array($primarySkill, $myServiceIds, true)) {
        $myServiceIds = array_values(array_unique(array_merge([$primarySkill], array_diff($myServiceIds, [$primarySkill]))));
    }

    // Refresh portfolio from the moderation-approved table.
    $stmt = $pdo->prepare("SELECT * FROM portfolio_images WHERE worker_id=? AND status <> 'archived' ORDER BY created_at DESC");
    $stmt->execute([$wp['id']]);
    $portfolioImages = $stmt->fetchAll();
}

$pageTitle = 'My Profile';
$extraHead = '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">';
$bacolodBarangays = function_exists('getBacolodBarangayCoordinates') ? getBacolodBarangayCoordinates() : [];
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div><h1>My Profile</h1><p>Manage your services, rates, and information.</p></div>
</div>

<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<?php if ($pendingDeletionRequest): ?>
  <div class="alert alert-info">Account deletion request #<?= (int)$pendingDeletionRequest['id'] ?> is pending administrator review.</div>
<?php endif; ?>

<div class="card" style="margin-bottom:1.5rem">
  <h3 style="margin-bottom:.75rem">Selected Skills</h3>
  <?php if ($myServiceIds): ?>
  <div style="display:flex;flex-wrap:wrap;gap:.5rem">
    <?php foreach ($categories as $cat): ?>
      <?php if (in_array((int)$cat['id'], $myServiceIds, true)): ?>
      <span class="badge badge-neutral" style="gap:4px;"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 14) ?> <?= e($cat['name']) ?></span>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
  <?php else: ?><p style="font-size:.875rem;color:var(--text-muted);margin:0">No skills selected yet.</p><?php endif; ?>
</div>

<div class="profile-layout">
  <!-- Profile Card -->
  <div>
    <div class="card text-center" style="margin-bottom:1rem">
      <div class="worker-avatar" style="width:72px;height:72px;font-size:1.75rem;margin:0 auto 1rem">
        <?= strtoupper(substr($user['name'],0,1)) ?>
      </div>
      <h3 style="display:flex;align-items:center;justify-content:center;gap:6px;"><?= e($user['name']) ?> <?php if ($user['is_verified']): ?><span class="badge badge-success" title="Verified worker" style="display:inline-flex;align-items:center;padding:2px 4px;"><?= svgIcon('checkmark', 12) ?></span><?php endif; ?></h3>
      <p style="font-size:.875rem;margin:.25rem 0"><?= e($user['email']) ?></p>
      <div class="stars" style="justify-content:center;margin:.5rem 0;display:flex;align-items:center;gap:4px;">
        <?= renderStarRating($wp['avg_rating']??0, 5, 14) ?>
        <span style="font-size:.8rem;color:var(--text-muted);margin-left:.25rem"><?= number_format($wp['avg_rating']??0,1) ?></span>
      </div>
      <?php if (!$user['is_verified']): ?>
      <div class="bg-warning-subtle text-warning fw-600" style="margin-top:.5rem;padding:.55rem .75rem;border-radius:var(--radius-md);font-size:.75rem;">
        Verification pending: pricing is limited to suggested category ranges.
      </div>
      <?php else: ?>
      <div class="bg-success-subtle text-success fw-600" style="margin-top:.5rem;padding:.55rem .75rem;border-radius:var(--radius-md);font-size:.75rem;">
        Verified worker: premium rate is available.
      </div>
      <?php endif; ?>
      <div style="font-size:.72rem;color:var(--text-muted);margin-top:.25rem;display:flex;flex-direction:column;gap:.2rem;align-items:center">
        <div style="display:flex;align-items:center;gap:4px;"><strong>Punctuality:</strong> <?= $reviewBreakdown['punctuality'] ? number_format((float)$reviewBreakdown['punctuality'],1) . ' ' . svgIcon('star', 12) : '—' ?></div>
        <div style="display:flex;align-items:center;gap:4px;"><strong>Quality:</strong> <?= $reviewBreakdown['quality'] ? number_format((float)$reviewBreakdown['quality'],1) . ' ' . svgIcon('star', 12) : '—' ?></div>
        <div style="display:flex;align-items:center;gap:4px;"><strong>Communication:</strong> <?= $reviewBreakdown['communication'] ? number_format((float)$reviewBreakdown['communication'],1) . ' ' . svgIcon('star', 12) : '—' ?></div>
      </div>
      <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:0.5rem;margin-top:1rem;text-align:center;">
        <div>
          <?php 
            $realJobsCount = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE worker_id=" . (int)$user['id'] . " AND status='completed'")->fetchColumn(); 
            $realEarnings  = (float)$pdo->query("SELECT COALESCE(SUM(total_price), 0) FROM bookings WHERE worker_id=" . (int)$user['id'] . " AND status='completed'")->fetchColumn();
          ?>
          <div style="font-size:1.15rem;font-weight:700"><?= $realJobsCount ?></div>
          <div style="font-size:.72rem;color:var(--text-muted)">Jobs</div>
        </div>
        <div>
          <div style="font-size:1.15rem;font-weight:700"><?= $wp['experience_years'] ?? 0 ?></div>
          <div style="font-size:.72rem;color:var(--text-muted)">Years</div>
        </div>
        <div>
          <div style="font-size:1.15rem;font-weight:700">₱<?= number_format($wp['hourly_rate']??0,0) ?></div>
          <div style="font-size:.72rem;color:var(--text-muted)">/hr</div>
        </div>
        <div>
          <div style="font-size:1.15rem;font-weight:700;color:#10B981;">₱<?= number_format($realEarnings, 0) ?></div>
          <div style="font-size:.72rem;color:var(--text-muted)">Earned</div>
        </div>
      </div>
      <?php $primarySkillName = ''; if (!empty($myServiceIds)) { foreach ($categories as $cat) { if ((int)$cat['id'] === (int)($myServiceIds[0] ?? 0)) { $primarySkillName = $cat['name']; break; } } } ?>
      <?php if ($primarySkillName): ?>
      <div class="bg-primary-subtle text-primary fw-600" style="margin-top:1rem; padding:.75rem; border-radius:var(--radius-md); font-size:.85rem; text-align:center;">
        Primary skill: <?= e($primarySkillName) ?>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Edit Form -->
  <div class="card">
    <h3 style="margin-bottom:1.5rem">Edit Profile</h3>
    <form method="POST" enctype="multipart/form-data" data-loading>
      <input type="hidden" name="csrf_token" value="<?= csrf() ?>">

      <div class="form-row">
        <div class="form-group">
          <label for="name">Full Name *</label>
          <input id="name" type="text" name="name" class="form-control" value="<?= e($user['name'] ?? '') ?>" placeholder="Juan Dela Cruz" required>
        </div>
        <div class="form-group">
          <label for="phone">Phone Number</label>
          <input id="phone" type="tel" name="phone" class="form-control" value="<?= e($user['phone']??'') ?>" placeholder="09XXXXXXXXX">
        </div>
      </div>
      
      <div class="form-row">
        <div class="form-group">
          <label for="address">City / Area</label>
          <input id="address" type="text" name="address" class="form-control" value="<?= e($user['address']??'') ?>" placeholder="e.g. Bacolod City">
        </div>
        <div class="form-group">
          <label for="experience_years">Years of Experience</label>
          <input id="experience_years" type="number" name="experience_years" class="form-control" min="0" max="50" value="<?= $wp['experience_years'] ?? 0 ?>">
        </div>
      </div>

      <div class="form-group">
        <label for="bio">Bio / Introduction</label>
        <textarea id="bio" name="bio" class="form-control" rows="3" placeholder="Tell customers about your experience…"><?= e($wp['bio']??'') ?></textarea>
      </div>

      <div class="form-group">
        <label for="certifications">Certifications & Licenses</label>
        <textarea id="certifications" name="certifications" class="form-control" rows="2" placeholder="List any relevant certifications, licenses, or NC II credentials…"><?= e($wp['certifications']??'') ?></textarea>
        <small class="form-text">Tip: To display official verified badges next to your name and skills, submit official documentation in <a href="verification.php" style="color:var(--color-primary);font-weight:600;text-decoration:underline;">Verification & Certifications</a>.</small>
      </div>

      <div class="form-group">
        <label for="hourly_rate">Hourly Rate (₱)</label>
        <input id="hourly_rate" type="number" name="hourly_rate" class="form-control" min="0" step="0.01" value="<?= $wp['hourly_rate']??0 ?>" style="max-width: 200px;">
        <label for="minimum_billable_hours">Minimum billable duration (hours)</label>
        <input id="minimum_billable_hours" name="minimum_billable_hours" type="number" min="1" max="8" step="0.5" class="form-control" value="<?= e((string)($wp['minimum_billable_hours'] ?? 1)) ?>">
        <small id="minimumLaborCharge">Minimum labor charge: ₱<?= number_format((float)$wp['hourly_rate'] * (float)($wp['minimum_billable_hours'] ?? 1), 2) ?>. Billing minimum only; actual work duration is recorded separately.</small>
        <script>
        document.addEventListener('DOMContentLoaded', () => {
          const rate = document.getElementById('hourly_rate');
          const minimum = document.getElementById('minimum_billable_hours');
          const refresh = () => { document.getElementById('minimumLaborCharge').textContent = 'Minimum labor charge: ₱' + (Math.round(Math.round((Number(rate.value)||0) * 100) * (Number(minimum.value)||1)) / 100).toFixed(2) + '. Billing minimum only; actual work duration is recorded separately.'; };
          rate.addEventListener('input', refresh); minimum.addEventListener('input', refresh);
        });
        </script>
        <?php if (!$user['is_verified']): ?><small class="form-text">Unverified workers must stay within the suggested rate range for their selected category. Verified workers can set their own rate.</small><?php else: ?><small class="form-text">Your verified status allows you to set a free-form hourly rate.</small><?php endif; ?>
      </div>

      <div class="form-group">
        <label for="service_radius_km">Service Radius (km)</label>
        <input id="service_radius_km" type="number" name="service_radius_km" class="form-control" min="1" max="50" step="1" value="<?= (int)($wp['service_radius_km'] ?? 10) ?>" style="max-width: 180px;">
        <small class="form-text">This controls how far customers can see your service location in matching results.</small>
      </div>

      <div class="form-group" style="background:var(--bg-secondary);padding:1.25rem;border-radius:var(--radius-md);border:1px solid var(--border);">
        <label style="font-weight:600;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;">
          <span style="display:inline-flex;align-items:center;gap:6px;"><?= svgIcon('pin', 16) ?> Saved Base Service Location (Bacolod City)</span>
          <button type="button" id="btnUseCurrentLoc" class="btn btn-secondary btn-sm" style="display:inline-flex;align-items:center;gap:4px;">
            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><line x1="12" y1="2" x2="12" y2="4"/><line x1="12" y1="20" x2="12" y2="22"/><line x1="2" y1="12" x2="4" y2="12"/><line x1="20" y1="12" x2="22" y2="12"/></svg>
            Use Current Location
          </button>
        </label>
        <p style="font-size:0.8rem;color:var(--text-muted);margin:0.25rem 0 0.75rem;">
          Select your Barangay or drag the pin on the map. This base location allows customers to find you even when you are offline.
        </p>
        
        <div style="margin-bottom:0.75rem;">
          <label for="barangayPreset" style="font-size:0.8rem;color:var(--text-muted);">Quick Barangay / Area Selector</label>
          <select id="barangayPreset" class="form-control" style="font-size:0.875rem;">
            <option value="">-- Choose Barangay to jump pin --</option>
            <?php foreach ($bacolodBarangays as $bName => $bCoords): ?>
              <option value="<?= e($bName) ?>" data-lat="<?= $bCoords[0] ?>" data-lng="<?= $bCoords[1] ?>"><?= e($bName) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div id="serviceLocationMap" style="height:220px;border-radius:var(--radius-md);border:1px solid var(--border);position:relative;z-index:1;"></div>

        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:0.5rem;flex-wrap:wrap;gap:0.5rem;">
          <div id="pinStatusText" style="font-size:0.78rem;color:var(--color-primary);font-weight:600;">
            <?= (!empty($wp['service_lat']) && !empty($wp['service_lng'])) ? 'Pinned at: Lat ' . number_format((float)$wp['service_lat'], 4) . ', Lng ' . number_format((float)$wp['service_lng'], 4) : 'No pin set yet. Click on the map or select a Barangay.' ?>
          </div>
          <button type="button" id="btnClearPin" class="btn btn-ghost btn-sm" style="font-size:0.75rem;padding:2px 8px;">Clear Pin</button>
        </div>

        <!-- Coordinates synced with map pin -->
        <input id="service_lat" type="hidden" name="service_lat" value="<?= e((string)($wp['service_lat'] ?? '')) ?>">
        <input id="service_lng" type="hidden" name="service_lng" value="<?= e((string)($wp['service_lng'] ?? '')) ?>">
      </div>

      <label style="display:flex;align-items:flex-start;gap:.65rem;padding:.85rem;border:1px solid var(--border);border-radius:var(--radius-md);margin-bottom:1rem;">
        <input type="checkbox" name="accepts_advance_booking" value="1" <?= !empty($wp['accepts_advance_booking']) ? 'checked' : '' ?> style="margin-top:.2rem;accent-color:var(--color-primary);">
        <span><strong>Accept advance booking requests while offline</strong><small class="form-text" style="display:block">Requests remain pending until you accept them. Turning this off keeps your profile discoverable but prevents new advance requests.</small></span>
      </label>

      <div class="form-group">
        <label for="primary_skill">Primary Skill</label>
        <select id="primary_skill" name="primary_skill" class="form-control">
          <option value="">Select your main skill</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= $cat['id'] ?>" <?= (!empty($myServiceIds) && (int)$cat['id'] === (int)($myServiceIds[0] ?? 0)) ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label>Services Offered</label>
        <div class="grid-2" style="gap:.75rem;margin-top:.5rem">
          <?php foreach ($categories as $cat): ?>
          <label style="display:flex;align-items:center;gap:.625rem;padding:.75rem;background:var(--bg-secondary);border-radius:var(--radius-md);cursor:pointer;border:1px solid var(--border);transition:var(--transition)">
            <input type="checkbox" name="services[]" value="<?= $cat['id'] ?>" <?= in_array($cat['id'],$myServiceIds)?'checked':'' ?> style="accent-color:var(--color-primary);width:16px;height:16px">
            <span style="display:flex;align-items:center;gap:6px;"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 18) ?> <?= e($cat['name']) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="form-group" style="margin-top:1.5rem;">
        <label for="portfolio_images" style="display:flex;align-items:center;gap:6px;"><?= svgIcon('camera', 18) ?> Upload Portfolio Images (Optional)</label>
        <input type="file" name="portfolio_images[]" id="portfolio_images" class="form-control" multiple accept="image/jpeg, image/png, image/webp" style="background:var(--bg-secondary);padding:.5rem;">
        <small class="form-text">Showcase your past work. You can select multiple images (JPG, PNG, WEBP).</small>
      </div>

      <hr style="margin:2rem 0; border:none; border-top:1px solid var(--border);">
      <h4 style="margin-bottom:1rem">Change Password <span style="font-size:0.75rem;color:var(--text-muted);font-weight:normal">(Optional)</span></h4>
      
      <div class="form-group">
        <label for="current_password">Current Password</label>
        <input id="current_password" type="password" name="current_password" class="form-control" placeholder="Leave blank to keep current">
      </div>
      <div class="form-row">
        <div class="form-group">
          <label for="new_password">New Password</label>
          <input id="new_password" type="password" name="new_password" class="form-control" placeholder="Min. 6 characters">
        </div>
        <div class="form-group">
          <label for="confirm_password">Confirm New Password</label>
          <input id="confirm_password" type="password" name="confirm_password" class="form-control" placeholder="Min. 6 characters">
        </div>
      </div>

      <button type="submit" class="btn btn-primary btn-lg mt-2">Save Profile</button>
    </form>
    
    <!-- Portfolio Gallery -->
    <div style="margin-top:3rem;">
        <h4 style="margin-bottom:1rem;">My Portfolio Gallery</h4>
        <?php if (!empty($portfolioImages)): ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:1rem;">
            <?php foreach ($portfolioImages as $img): ?>
            <?php 
                $path = $img['file_path'] ?? $img['image_path'] ?? '';
                if (!str_starts_with($path, 'assets/')) {
                    $path = 'assets/uploads/portfolio/' . $path;
                }
                $imgUrl = BASE_URL . '/api/serve_document.php?type=portfolio&id=' . (int)$img['id'];
            ?>
            <div style="position:relative;border-radius:var(--radius-md);overflow:hidden;border:1px solid var(--border);aspect-ratio:1;">
                <img src="<?= e($imgUrl) ?>" alt="Portfolio Image" style="width:100%;height:100%;object-fit:cover;cursor:pointer;" onclick="viewImage('<?= e($imgUrl) ?>', 'Portfolio Image')">
                <?php if (isset($img['status'])): ?>
                <span class="badge" style="position:absolute;bottom:5px;left:5px;font-size:0.65rem;background:rgba(0,0,0,0.7);color:#fff;">
                  <?= e(ucwords(str_replace('_', ' ', $img['status']))) ?>
                </span>
                <?php endif; ?>
                <form method="POST" data-confirm="Archive this portfolio image?" style="position:absolute;top:5px;right:5px;margin:0"><input type="hidden" name="csrf_token" value="<?= csrf() ?>"><input type="hidden" name="action" value="archive_portfolio"><input type="hidden" name="id" value="<?= (int)$img['id'] ?>"><button type="submit" class="btn-icon-danger" style="width:24px;height:24px;font-size:1.1rem;line-height:1;" aria-label="Archive image" data-tooltip="Archive">&times;</button></form>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p style="color:var(--text-muted);font-size:0.9rem;padding:1.5rem;background:var(--bg-secondary);border-radius:var(--radius-md);border:1px dashed var(--border);text-align:center;">
            <?= svgIcon('camera', 20) ?> You haven't uploaded any portfolio images yet.<br>
            <span style="font-size:0.8rem;">Upload photos of your past work to build trust and attract more customers!</span>
        </p>
        <?php endif; ?>
    </div>
  </div>
</div>
<?php if (!$pendingDeletionRequest): ?>
<div class="card" style="margin-top:1.5rem">
  <h3>Account deletion</h3>
  <p>Request that an administrator review deletion of your account and associated information. This does not delete data automatically.</p>
  <form method="POST" data-confirm="Send an account deletion request to the administrator? Your account will not be deleted immediately.">
    <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
    <input type="hidden" name="action" value="request_account_deletion">
    <button type="submit" class="btn btn-outline">Request account deletion</button>
  </form>
</div>
<?php endif; ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const defaultLat = <?= !empty($wp['service_lat']) ? (float)$wp['service_lat'] : 10.6765 ?>;
    const defaultLng = <?= !empty($wp['service_lng']) ? (float)$wp['service_lng'] : 122.9509 ?>;
    const hasExistingPin = <?= (!empty($wp['service_lat']) && !empty($wp['service_lng'])) ? 'true' : 'false' ?>;

    const latInput = document.getElementById('service_lat');
    const lngInput = document.getElementById('service_lng');
    const statusText = document.getElementById('pinStatusText');
    const brgySelect = document.getElementById('barangayPreset');
    const btnUseLoc = document.getElementById('btnUseCurrentLoc');
    const btnClear = document.getElementById('btnClearPin');

    const map = L.map('serviceLocationMap').setView([defaultLat, defaultLng], hasExistingPin ? 14 : 12);

    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap contributors',
        maxZoom: 18
    }).addTo(map);

    let marker = null;

    function updatePin(lat, lng) {
        lat = parseFloat(lat.toFixed(6));
        lng = parseFloat(lng.toFixed(6));
        latInput.value = lat;
        lngInput.value = lng;
        statusText.textContent = `Pinned at: Lat ${lat.toFixed(4)}, Lng ${lng.toFixed(4)} (Bacolod City)`;
        statusText.style.color = 'var(--color-primary)';

        if (!marker) {
            marker = L.marker([lat, lng], { draggable: true }).addTo(map);
            marker.on('dragend', function(e) {
                const pos = e.target.getLatLng();
                updatePin(pos.lat, pos.lng);
            });
        } else {
            marker.setLatLng([lat, lng]);
        }
    }

    if (hasExistingPin) {
        updatePin(defaultLat, defaultLng);
    }

    map.on('click', function(e) {
        updatePin(e.latlng.lat, e.latlng.lng);
    });

    brgySelect.addEventListener('change', function() {
        const opt = this.options[this.selectedIndex];
        if (!opt || !opt.dataset.lat) return;
        const bLat = parseFloat(opt.dataset.lat);
        const bLng = parseFloat(opt.dataset.lng);
        map.setView([bLat, bLng], 14);
        updatePin(bLat, bLng);
    });

    btnClear.addEventListener('click', function() {
        if (marker) {
            map.removeLayer(marker);
            marker = null;
        }
        latInput.value = '';
        lngInput.value = '';
        brgySelect.value = '';
        statusText.textContent = 'Pin cleared. Click on the map or select a Barangay.';
        statusText.style.color = 'var(--text-muted)';
    });

    btnUseLoc.addEventListener('click', function() {
        if (!navigator.geolocation) {
            if (typeof SwalToast !== 'undefined') {
                SwalToast.fire({ icon: 'warning', title: 'Geolocation is not supported by your browser.' });
            } else {
                alert('Geolocation is not supported by your browser.');
            }
            return;
        }
        btnUseLoc.disabled = true;
        btnUseLoc.textContent = 'Locating...';

        navigator.geolocation.getCurrentPosition(
            function(pos) {
                btnUseLoc.disabled = false;
                btnUseLoc.innerHTML = '<svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><line x1="12" y1="2" x2="12" y2="4"/><line x1="12" y1="20" x2="12" y2="22"/><line x1="2" y1="12" x2="4" y2="12"/><line x1="20" y1="12" x2="22" y2="12"/></svg> Use Current Location';
                const lat = pos.coords.latitude;
                const lng = pos.coords.longitude;
                map.setView([lat, lng], 15);
                updatePin(lat, lng);
            },
            function(err) {
                btnUseLoc.disabled = false;
                btnUseLoc.innerHTML = '<svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="8"/><line x1="12" y1="2" x2="12" y2="4"/><line x1="12" y1="20" x2="12" y2="22"/><line x1="2" y1="12" x2="4" y2="12"/><line x1="20" y1="12" x2="22" y2="12"/></svg> Use Current Location';
                if (typeof SwalToast !== 'undefined') {
                    SwalToast.fire({ icon: 'info', title: 'Could not retrieve your location. Please select your Barangay or click on the map.' });
                } else {
                    alert('Could not retrieve your location. Please select your Barangay from the dropdown or click on the map.');
                }
            },
            { enableHighAccuracy: true, timeout: 8000 }
        );
    });
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
