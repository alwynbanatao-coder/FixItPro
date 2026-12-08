<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/worker_profile_workflows.php';
// Publicly accessible for visitors to explore worker qualifications
$user = getCurrentUser();
$pdo  = getDB();
$schemaReady = workerEligibilitySchemaReady($pdo);

$workerId = (int)($_GET['id'] ?? 0);

// Fetch worker profile (without private home address)
require_once __DIR__ . '/../includes/classes/SpecificQuoteReviewService.php';
$pubRev = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo);
$pubRevR = SpecificQuoteReviewService::publishedWorkerReviewSql($pdo, 'r');
$stmt = $pdo->prepare("
        SELECT u.name, u.avatar, u.is_verified, wp.*,
          (SELECT COUNT(*) FROM bookings b WHERE b.worker_id=u.id AND b.status='completed') AS total_jobs,
          COALESCE((SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id=u.id AND {$pubRevR}), wp.avg_rating, 0.00) AS avg_rating
    FROM users u
    JOIN worker_profiles wp ON u.id = wp.user_id
    WHERE u.id = ? AND u.role = 'worker' AND u.is_active=1 AND u.is_verified=1 AND u.email_verified_at IS NOT NULL
");
$stmt->execute([$workerId]);
$worker = $stmt->fetch();

if (!$worker) {
    flash('error', 'Worker not found.');
    redirect(isLoggedIn() ? '/customer/dashboard.php' : '/');
}

$busyStmt = $pdo->prepare("SELECT 1 FROM bookings WHERE worker_id=? AND status IN ('arrived','in_progress') LIMIT 1");
$busyStmt->execute([$worker['user_id']]);
$isBusy = (bool)$busyStmt->fetchColumn();
$isOnline = (bool)$worker['is_available'];
$acceptsAdvance = (bool)($worker['accepts_advance_booking'] ?? 1);
$savedCoordinatesValid = $worker['service_lat'] !== null && $worker['service_lng'] !== null
  && isWithinBacolodBoundary((float)$worker['service_lat'], (float)$worker['service_lng']);
$locationLabel = $savedCoordinatesValid ? 'Saved service-area location' : 'Service location not set';
$availabilityLabel = $isOnline ? 'Online' : ($acceptsAdvance ? 'Offline / Advance Booking' : 'Unavailable — Not Accepting Bookings');
$canRequestBooking = $isOnline || $acceptsAdvance;
$minimumHours = (float)($worker['minimum_billable_hours'] ?? 1);

// Fetch approved worker certifications
$certListStmt = $pdo->prepare("
    SELECT cert_name, issuing_body
    FROM worker_certifications
    WHERE worker_id = ? AND status = 'approved'
    ORDER BY created_at DESC
");
$certListStmt->execute([$worker['id']]);
$approvedCerts = $certListStmt->fetchAll();

$specificCutover = BookingPricing::specificQuoteEnabled($pdo);
$requestedSpecificIds = [];
if (isset($_GET['services']) && is_string($_GET['services']) && preg_match('/^[1-9][0-9]*(,[1-9][0-9]*)*$/D', $_GET['services'])) {
    $requestedSpecificIds = array_values(array_unique(array_map('intval', explode(',', $_GET['services']))));
}

if ($specificCutover) {
    require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';
    $specificManager = new WorkerSpecificServiceManagement($pdo);
    $svcStmt = $pdo->prepare("
        SELECT sc.id, sc.name, sc.description, sc.scope_limitations, sc.qualification_class,
               c.id AS category_id, c.name AS category_name, c.icon,
               ws.starting_price, ws.starting_price_unit, ws.evidence_summary
        FROM worker_specific_services ws
        JOIN service_catalog sc ON sc.id = ws.service_id AND sc.is_active = 1 AND sc.available_for_new_bookings = 1 AND ws.starting_price IS NOT NULL AND ws.starting_price > 0 AND ws.starting_price_unit = sc.reference_price_unit
        JOIN categories c ON c.id = sc.category_id AND c.is_active = 1
        WHERE ws.worker_id = ? AND ws.approval_status = 'approved' AND ws.is_active = 1
        ORDER BY c.id ASC, sc.id ASC
    ");
    $svcStmt->execute([$worker['id']]);
    $rawSpecific = $svcStmt->fetchAll(PDO::FETCH_ASSOC);
    $services = array_values(array_filter(
        $rawSpecific,
        static fn(array $row): bool => $specificManager->eligibility((int)$worker['id'], (int)$row['id'], true)['eligible']
    ));
    $canRequestBooking = $canRequestBooking && count($services) > 0;
    $offeredServiceIds = array_map(static fn($service) => (int)$service['id'], $services);
    $matchedRequested = array_values(array_intersect($requestedSpecificIds, $offeredServiceIds));
    $selectedServiceId = count($matchedRequested) === 1 ? (int)$matchedRequested[0] : (count($services) === 1 ? (int)$services[0]['id'] : 0);
    $worker['hourly_rate'] = 0.0;
    $bookingQuery = ['worker_id' => (int)$worker['user_id']];
    if ($matchedRequested) {
        $bookingQuery['services'] = implode(',', $matchedRequested);
    } elseif ($selectedServiceId) {
        $bookingQuery['services'] = (string)$selectedServiceId;
    }
    $bookingUrl = BASE_URL . '/customer/discover.php?' . http_build_query($bookingQuery);
} else {
    // Fetch categories this worker offers (only eligible categories if schema is ready)
    if ($schemaReady) {
        $svcStmt = $pdo->prepare("
            SELECT c.id, c.name, c.icon, c.eligibility_tier, c.permitted_scope, c.excluded_scope,
                   ws.declared_skills, ws.declared_tools, ws.hourly_rate
            FROM worker_services ws
            JOIN categories c ON ws.category_id = c.id
            WHERE ws.worker_id = ? AND c.is_active = 1 AND ws.status = 'eligible'
            ORDER BY c.name
        ");
    } else {
        $svcStmt = $pdo->prepare("
            SELECT c.id, c.name, c.icon, ws.hourly_rate
            FROM worker_services ws
            JOIN categories c ON ws.category_id = c.id
            WHERE ws.worker_id = ? AND c.is_active = 1
            ORDER BY c.name
        ");
    }
    $svcStmt->execute([$worker['id']]);
    $services = $svcStmt->fetchAll();
    if ($schemaReady) {
      require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';
      $eligibility = new WorkerCategoryEligibilityService($pdo);
      $services = array_values(array_filter($services, static fn($service) => $eligibility->evaluateCategoryEligibility((int)$worker['id'], (int)$service['id'])['eligible']));
    }
    $canRequestBooking = $canRequestBooking && count($services) > 0;
    $selectedServiceId = (int)($_GET['category'] ?? 0);
    $offeredServiceIds = array_map(static fn($service) => (int)$service['id'], $services);
    if (!in_array($selectedServiceId, $offeredServiceIds, true)) {
      // If worker offers only one service, automatically select it to avoid asking again
      $selectedServiceId = count($services) === 1 ? (int)$services[0]['id'] : 0;
    }
    $worker['hourly_rate'] = $selectedServiceId
      ? (float)array_values(array_filter($services, static fn($service) => (int)$service['id'] === $selectedServiceId))[0]['hourly_rate']
      : ($services ? min(array_map(static fn($service) => (float)$service['hourly_rate'], $services)) : 0.0);
    $bookingQuery = ['worker_id' => (int)$worker['user_id']];
    if ($selectedServiceId) {
        $bookingQuery['category'] = $selectedServiceId;
    }
    $bookingUrl = BASE_URL . '/customer/book.php?' . http_build_query($bookingQuery);
}

// Fetch portfolio images
$portStmt = $pdo->prepare("SELECT * FROM portfolio_images WHERE worker_id=? AND status='approved' ORDER BY created_at DESC");
$portStmt->execute([$worker['id']]);
$portfolioImages = $portStmt->fetchAll();

// Fetch reviews
$revStmt = $pdo->prepare("
    SELECT r.*, u.name AS customer_name 
    FROM reviews r 
    JOIN users u ON r.customer_id = u.id 
    WHERE r.worker_id = ? AND {$pubRevR}
    ORDER BY r.created_at DESC
");
$revStmt->execute([$worker['user_id']]);
$reviews = $revStmt->fetchAll();

// Review Breakdown
$reviewBreakdown = $pdo->prepare("SELECT AVG(punctuality_rating) AS punctuality, AVG(quality_rating) AS quality, AVG(communication_rating) AS communication FROM reviews WHERE worker_id=? AND {$pubRev}");
$reviewBreakdown->execute([$worker['user_id']]);
$breakdown = $reviewBreakdown->fetch();

$pageTitle = $worker['name'] . ' - Profile';
include __DIR__ . '/../includes/header.php';
?>

<ul class="breadcrumbs worker-profile-breadcrumbs">
  <li class="breadcrumb-item"><a href="<?= isLoggedIn() ? BASE_URL . '/customer/dashboard.php' : BASE_URL . '/' ?>"><?= isLoggedIn() ? 'Dashboard' : 'Home' ?></a></li>
  <li class="breadcrumb-item active"><?= e($worker['name']) ?></li>
</ul>

<?php
$avatarUrl = null;
if (!empty($worker['avatar'])) {
    $av = $worker['avatar'];
    if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
        $avatarUrl = $av;
    } elseif (str_starts_with($av, 'assets/')) {
        $avatarUrl = BASE_URL . '/' . $av;
    } else {
        $avatarUrl = BASE_URL . '/assets/uploads/avatars/' . $av;
    }
}
?>
<div class="worker-profile-page">
  <section class="worker-profile-hero card" aria-labelledby="workerProfileName">
    <div class="worker-profile-identity">
      <div class="worker-profile-avatar">
        <?php if ($avatarUrl): ?>
          <img src="<?= e($avatarUrl) ?>" alt="<?= e($worker['name']) ?>" width="96" height="96" decoding="async">
        <?php else: ?>
          <?= e(mb_substr($worker['name'], 0, 1)) ?>
        <?php endif; ?>
      </div>
      <div class="worker-profile-heading">
        <div class="worker-profile-badges">
          <?php if ($worker['is_verified']): ?>
            <span class="worker-profile-verified"><?= svgIcon('checkmark', 13) ?> Verified worker</span>
          <?php endif; ?>
          <span class="worker-profile-availability <?= $isOnline ? 'online' : ($acceptsAdvance ? 'advance' : 'unavailable') ?>">
            <span class="worker-profile-status-dot"></span><?= e($availabilityLabel) ?>
          </span>
          <?php if ($canRequestBooking): ?><small>Appointment times are checked when you choose a schedule.</small><?php endif; ?>
        </div>
        <h1 id="workerProfileName"><?= e($worker['name']) ?></h1>
        <div class="worker-profile-meta">
          <span><?= svgIcon('pin', 15) ?> Bacolod City · <?= e($locationLabel) ?></span>
          <span class="worker-profile-rating">
            <?php if (count($reviews) > 0): ?>
              <?= renderStarRating($worker['avg_rating'], 5, 15) ?>
              <strong><?= number_format((float)$worker['avg_rating'], 1) ?></strong>
              <span><?= count($reviews) ?> <?= count($reviews) === 1 ? 'review' : 'reviews' ?></span>
            <?php else: ?>
              <span>No reviews yet</span>
            <?php endif; ?>
          </span>
        </div>
        <?php if ($services): ?>
          <div class="worker-profile-services" aria-label="Services offered">
            <?php foreach ($services as $cat): ?>
              <span class="worker-profile-service-chip"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 14) ?> <?= e($cat['name']) ?></span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
    <div class="worker-profile-actions">
      <?php if ($canRequestBooking): ?>
        <a href="<?= e($bookingUrl) ?>" class="btn <?= $isOnline || $isBusy ? 'btn-primary' : 'btn-warning' ?>">
          <?= svgIcon('calendar', 17) ?> <?= $isBusy ? 'Check a future date' : ($isOnline ? 'Choose an appointment' : 'Check advance availability') ?>
        </a>
      <?php else: ?>
        <a href="<?= e(($user['role'] ?? '') === ROLE_CUSTOMER ? BASE_URL . '/customer/' . (BookingPricing::specificQuoteEnabled($pdo) ? 'discover.php' : 'book.php') : BASE_URL . '/#services') ?>" class="btn btn-primary">Browse other workers</a>
      <?php endif; ?>
      <a href="<?= isLoggedIn() ? BASE_URL . '/customer/dashboard.php' : BASE_URL . '/' ?>" class="btn btn-ghost">← Back</a>
    </div>
    <div class="worker-profile-stats" aria-label="Worker statistics">
      <div><strong><?= (int)($worker['total_jobs'] ?? 0) ?></strong><span>Jobs completed</span></div>
      <div><strong><?= (int)($worker['experience_years'] ?? 0) ?></strong><span>Years experience (Self-declared)</span></div>
      <div><?php if ($specificCutover): ?><strong>Fixed Quote</strong><span>Specific-service pricing</span><span>Confirmed by quotation</span><?php elseif ($services): ?><strong>₱<?= number_format((float)$worker['hourly_rate'], 2) ?></strong><span><?= $selectedServiceId ? 'Selected service hourly rate' : 'Hourly rates from' ?></span><span>₱<?= number_format((float)$worker['hourly_rate'] * $minimumHours, 2) ?> minimum labor (<?= $minimumHours ?> h)</span><?php else: ?><strong>—</strong><span>No eligible service rates available</span><?php endif; ?></div>
      <div class="worker-profile-breakdown">
        <strong>Customer feedback</strong>
        <span>Punctuality <?= $breakdown['punctuality'] ? number_format((float)$breakdown['punctuality'], 1) . '/5' : '—' ?></span>
        <span>Quality <?= $breakdown['quality'] ? number_format((float)$breakdown['quality'], 1) . '/5' : '—' ?></span>
        <span>Communication <?= $breakdown['communication'] ? number_format((float)$breakdown['communication'], 1) . '/5' : '—' ?></span>
      </div>
    </div>
  </section>

  <div class="worker-profile-content">
    <div class="worker-profile-main">
    
    <section class="card worker-profile-panel worker-profile-about">
        <h2 class="worker-profile-section-title"><?= svgIcon('user', 18) ?> About <?= e(explode(' ', trim($worker['name']))[0]) ?></h2>
        <p style="white-space:pre-wrap; font-size:0.95rem; line-height:1.6;"><?= e($worker['bio'] ?: 'No bio provided.') ?></p>

        <h3 class="worker-profile-subtitle"><?= svgIcon('calendar', 16) ?> Availability</h3>
        <p style="white-space:pre-wrap; font-size:0.9rem; line-height:1.5;"><?= e($worker['availability_note'] ?: 'No availability note provided.') ?></p>
        
        <?php if ($worker['certifications']): ?>
        <h3 class="worker-profile-subtitle"><?= svgIcon('checkmark', 16) ?> Certifications</h3>
        <p style="white-space:pre-wrap; font-size:0.9rem; line-height:1.5; color:var(--text-primary);"><?= e($worker['certifications']) ?></p>
        <?php endif; ?>
    </section>

    <?php if (!empty($approvedCerts)): ?>
    <section class="card worker-profile-panel">
        <h2 class="worker-profile-section-title"><?= svgIcon('shield', 18) ?> Verified qualifications</h2>
        <div style="display:flex;flex-direction:column;gap:0.6rem;">
          <?php foreach ($approvedCerts as $c): ?>
          <div style="padding:0.65rem 0.85rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);display:flex;align-items:center;justify-content:space-between;">
            <strong style="font-size:0.9rem;display:flex;align-items:center;gap:6px;">
              <?= svgIcon('checkmark', 14, '', 'color:#10B981;') ?> <?= e($c['cert_name']) ?>
            </strong>
            <span style="font-size:0.8rem;color:var(--text-muted);"><?= e($c['issuing_body'] ?: 'Accredited Body') ?></span>
          </div>
          <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="card worker-profile-panel">
        <h2 class="worker-profile-section-title"><?= svgIcon('wrench', 18) ?> <?= $specificCutover ? 'Qualified services &amp; starting prices' : 'Services offered' ?></h2>
        <?php if ($services): ?>
        <div style="display:flex;flex-wrap:wrap;gap:.5rem">
          <?php foreach ($services as $cat): ?>
            <?php if ($specificCutover): ?>
              <a href="<?= BASE_URL ?>/customer/discover.php?worker_id=<?= (int)$worker['user_id'] ?>&amp;services=<?= (int)$cat['id'] ?>" class="worker-profile-service-link <?= ($selectedServiceId === (int)$cat['id'] || in_array((int)$cat['id'], $requestedSpecificIds ?? [], true)) ? 'selected' : '' ?>" title="Discover &amp; request <?= e($cat['name']) ?> with <?= e($worker['name']) ?>"><?= getCategoryIconSvg($cat['icon'] ?? $cat['category_name'], 16) ?> <?= e($cat['name']) ?> · From ₱<?= number_format((float)$cat['starting_price'], 2) ?>/<?= e($cat['starting_price_unit']) ?></a>
            <?php else: ?>
              <a href="<?= BASE_URL ?>/customer/book.php?worker_id=<?= (int)$worker['user_id'] ?>&category=<?= (int)$cat['id'] ?>" class="worker-profile-service-link <?= $selectedServiceId === (int)$cat['id'] ? 'selected' : '' ?>" title="Book <?= e($worker['name']) ?> for <?= e($cat['name']) ?>"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 16) ?> <?= e($cat['name']) ?> · ₱<?= number_format((float)$cat['hourly_rate'], 2) ?>/hr<?= $selectedServiceId === (int)$cat['id'] ? ' · Selected' : '' ?></a>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p style="font-size:.875rem;color:var(--text-muted);"><?= $specificCutover ? 'No qualified specific services are currently active for this worker.' : 'No services listed.' ?></p>
        <?php endif; ?>
    </section>

    <?php if ($specificCutover && !empty($services)): ?>
    <section class="card worker-profile-panel worker-profile-skills-panel" style="grid-column: 1 / -1;">
        <div style="display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border);padding-bottom:.75rem;margin-bottom:1rem;flex-wrap:wrap;gap:0.5rem;">
          <h2 class="worker-profile-section-title" style="margin:0;padding:0;border:none;"><?= svgIcon('tools', 18) ?> Service Scope &amp; Experience</h2>
          <span class="badge badge-success" style="font-size:0.75rem;padding:3px 8px;">Service-Level Qualified</span>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(280px, 1fr));gap:1rem;">
          <?php foreach ($services as $svc): ?>
          <div style="padding:0.85rem 1rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;font-weight:700;color:var(--text-primary);margin-bottom:0.35rem;flex-wrap:wrap;">
              <span style="display:inline-flex;align-items:center;gap:6px;"><?= getCategoryIconSvg($svc['icon'] ?? $svc['category_name'], 16) ?> <?= e($svc['name']) ?></span>
              <span style="font-size:0.8rem;color:var(--color-primary);">From ₱<?= number_format((float)$svc['starting_price'], 2) ?> / <?= e($svc['starting_price_unit']) ?></span>
            </div>
            <div style="font-size:0.8rem;color:var(--text-muted);margin-bottom:0.35rem;"><?= e($svc['category_name']) ?></div>
            <?php if (!empty($svc['scope_limitations'])): ?>
            <div style="font-size:0.84rem;color:var(--text-secondary);line-height:1.4;margin-bottom:0.35rem;">
              <strong style="color:var(--text-primary);">Scope:</strong> <?= e($svc['scope_limitations']) ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($svc['evidence_summary'])): ?>
            <div style="font-size:0.84rem;color:var(--text-secondary);line-height:1.4;">
              <strong style="color:var(--text-primary);">Relevant Experience:</strong> <?= e($svc['evidence_summary']) ?>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
    </section>
    <?php elseif (!$specificCutover && $schemaReady && !empty($services)): ?>
    <section class="card worker-profile-panel worker-profile-skills-panel" style="grid-column: 1 / -1;">
        <div style="display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border);padding-bottom:.75rem;margin-bottom:1rem;flex-wrap:wrap;gap:0.5rem;">
          <h2 class="worker-profile-section-title" style="margin:0;padding:0;border:none;"><?= svgIcon('tools', 18) ?> Declared Skills &amp; Equipment</h2>
          <span class="badge" style="font-size:0.75rem;background:var(--bg-secondary);border:1px solid var(--border);color:var(--text-muted);padding:3px 8px;border-radius:var(--radius-sm);">Self-declared by worker</span>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(280px, 1fr));gap:1rem;">
          <?php foreach ($services as $svc): ?>
          <div style="padding:0.85rem 1rem;background:var(--bg-secondary);border:1px solid var(--border);border-radius:var(--radius-md);">
            <div style="display:flex;align-items:center;gap:6px;font-weight:700;color:var(--text-primary);margin-bottom:0.5rem;">
              <?= getCategoryIconSvg($svc['icon'] ?? $svc['name'], 16) ?> <?= e($svc['name']) ?>
              <?php if (($svc['eligibility_tier'] ?? '') === 'credential_restricted'): ?>
                <span class="badge" style="font-size:0.65rem;background:rgba(234,88,12,0.1);color:var(--color-primary);border:1px solid rgba(234,88,12,0.25);">Restricted Trade</span>
              <?php endif; ?>
            </div>
            <?php if (!empty($svc['declared_skills'])): ?>
            <div style="font-size:0.84rem;margin-bottom:0.4rem;color:var(--text-secondary);line-height:1.4;">
              <strong style="color:var(--text-primary);">Skills:</strong> <?= e($svc['declared_skills']) ?>
            </div>
            <?php endif; ?>
            <?php if (!empty($svc['declared_tools'])): ?>
            <div style="font-size:0.84rem;color:var(--text-secondary);line-height:1.4;">
              <strong style="color:var(--text-primary);">Tools &amp; Equipment:</strong> <?= e($svc['declared_tools']) ?>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="card worker-profile-panel worker-profile-portfolio">
        <h2 class="worker-profile-section-title"><?= svgIcon('image', 18) ?> Portfolio</h2>
        <?php if (!empty($portfolioImages)): ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(100px,1fr));gap:0.75rem;">
            <?php foreach ($portfolioImages as $img): ?>
            <?php 
                $path = $img['file_path'] ?? $img['image_path'] ?? '';
                if (!str_starts_with($path, 'assets/')) {
                    $path = 'assets/uploads/portfolio/' . $path;
                }
                $imgUrl = BASE_URL . '/api/serve_document.php?type=portfolio&id=' . (int)$img['id'];
            ?>
            <button type="button" onclick="viewImage('<?= e($imgUrl) ?>', 'Portfolio Image')" style="display:block; aspect-ratio:1; border-radius:var(--radius-md); overflow:hidden; border:1px solid var(--border); padding:0; cursor:pointer; background:transparent;">
                <img src="<?= e($imgUrl) ?>" alt="Portfolio Image" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;">
            </button>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p style="font-size:.875rem;color:var(--text-muted);">No portfolio images uploaded.</p>
        <?php endif; ?>
    </section>

    <section class="card worker-profile-panel worker-profile-reviews">
      <h2 class="worker-profile-section-title"><?= svgIcon('star', 18) ?> Customer reviews <span class="worker-profile-review-count"><?= count($reviews) ?></span></h2>
      <?php if (empty($reviews)): ?>
      <p style="font-size:.875rem;color:var(--text-muted);margin:0">No public reviews yet.</p>
      <?php else: ?>
      <div style="display:flex;flex-direction:column;gap:1rem">
        <?php foreach ($reviews as $review): ?>
        <div style="padding:1rem;border:1px solid var(--border);border-radius:var(--radius-md);background:var(--bg-secondary);">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:.5rem;margin-bottom:.5rem;">
            <strong style="font-size:.9rem"><?= e(explode(' ', trim($review['customer_name']))[0] ?? 'Customer') ?> <?= isset(explode(' ', trim($review['customer_name']))[1][0]) ? strtoupper(substr(explode(' ', trim($review['customer_name']))[1],0,1)) . '.' : '' ?></strong>
            <span style="font-size:.85rem"><?= renderStarRating($review['rating'], 5, 14) ?></span>
          </div>
          <p style="font-size:.9rem;color:var(--text-secondary);margin:0;line-height:1.5;">"<?= e($review['comment'] ?: 'No comment provided.') ?>"</p>
          <?php if ($review['worker_reply']): ?>
          <div style="margin-top:.75rem;padding:.75rem 1rem;border:1px solid var(--border);background:var(--bg-card);font-size:.85rem;color:var(--text-secondary);border-radius:var(--radius-md);">
            <strong>Worker's response:</strong> <?= e($review['worker_reply']) ?>
          </div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>

    </div>
  </div>
</div>

<style>
.worker-profile-breadcrumbs { margin-top: 4.75rem; }
.worker-profile-page { max-width: 1180px; margin: 0 auto; padding-bottom: 2rem; }
.worker-profile-hero {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 1.25rem 2rem;
    align-items: center;
    padding: clamp(1.25rem, 3vw, 2rem);
    margin-bottom: 1.25rem;
    border: 1px solid var(--border);
    border-top: 3px solid var(--color-primary);
    box-shadow: var(--shadow-md);
}
.worker-profile-identity { display: flex; align-items: flex-start; gap: 1.25rem; min-width: 0; }
.worker-profile-avatar {
    width: 88px; height: 88px; flex: 0 0 88px; overflow: hidden;
    display: flex; align-items: center; justify-content: center;
    border: 3px solid var(--bg-card); border-radius: 50%;
    outline: 2px solid rgba(234, 88, 12, .22);
    background: var(--color-primary);
    color: #fff; font-size: 2rem; font-weight: 800; text-transform: uppercase;
}
.worker-profile-avatar img { width: 100%; height: 100%; object-fit: cover; }
.worker-profile-heading { min-width: 0; }
.worker-profile-heading h1 { margin: .35rem 0 .45rem; font-size: clamp(1.5rem, 3vw, 2rem); line-height: 1.2; }
.worker-profile-badges, .worker-profile-meta, .worker-profile-services { display: flex; align-items: center; flex-wrap: wrap; gap: .5rem; }
.worker-profile-verified, .worker-profile-availability, .worker-profile-service-chip {
    display: inline-flex; align-items: center; gap: .35rem; padding: .3rem .6rem;
    border: 1px solid var(--border); border-radius: 999px;
    background: var(--bg-secondary); color: var(--text-secondary);
    font-size: .75rem; font-weight: 650; line-height: 1.2;
}
.worker-profile-verified { color: #047857; background: rgba(16, 185, 129, .1); border-color: rgba(16, 185, 129, .24); }
.worker-profile-availability.online { color: #047857; background: rgba(16, 185, 129, .1); border-color: rgba(16, 185, 129, .24); }
.worker-profile-availability.busy, .worker-profile-availability.advance { color: #B45309; background: rgba(245, 158, 11, .1); border-color: rgba(245, 158, 11, .25); }
.worker-profile-status-dot { width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.worker-profile-meta { margin-bottom: .65rem; color: var(--text-muted); font-size: .84rem; }
.worker-profile-meta > span { display: inline-flex; align-items: center; gap: .35rem; }
.worker-profile-rating { color: #B45309; }
.worker-profile-rating strong { color: var(--text-primary); }
.worker-profile-rating > span:last-child { color: var(--text-muted); }
.worker-profile-services { gap: .4rem; }
.worker-profile-service-chip { font-size: .72rem; color: var(--color-primary); border-color: rgba(234, 88, 12, .2); background: var(--color-primary-subtle); }
.worker-profile-actions { display: flex; align-items: center; justify-content: flex-end; gap: .5rem; flex-wrap: wrap; }
.worker-profile-actions .btn { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; min-height: 44px; }
.worker-profile-stats {
    grid-column: 1 / -1; display: grid;
    grid-template-columns: repeat(3, minmax(100px, .7fr)) minmax(220px, 1.5fr);
    gap: .65rem; padding-top: 1rem; border-top: 1px solid var(--border);
}
.worker-profile-stats > div:not(.worker-profile-breakdown) {
    display: flex; flex-direction: column; justify-content: center;
    min-height: 64px; padding: .65rem .85rem;
    border: 1px solid var(--border); border-radius: var(--radius-md);
    background: var(--bg-secondary);
}
.worker-profile-stats strong { color: var(--text-primary); font-size: 1.15rem; line-height: 1.2; }
.worker-profile-stats span { color: var(--text-muted); font-size: .75rem; }
.worker-profile-breakdown {
    display: grid; grid-template-columns: repeat(3, 1fr); align-content: center;
    gap: .2rem .75rem; padding: .65rem .85rem;
    border: 1px solid var(--border); border-radius: var(--radius-md);
    background: var(--bg-secondary);
}
.worker-profile-breakdown strong { grid-column: 1 / -1; font-size: .82rem; }
.worker-profile-content { min-width: 0; }
.worker-profile-main { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1rem; align-items: start; }
.worker-profile-panel {
    min-width: 0; padding: 1.25rem;
    border: 1px solid var(--border); border-radius: var(--radius-lg);
    box-shadow: var(--shadow-sm);
}
.worker-profile-about, .worker-profile-portfolio, .worker-profile-reviews { grid-column: 1 / -1; }
.worker-profile-section-title {
    display: flex; align-items: center; gap: .55rem;
    margin: 0 0 1rem; padding-bottom: .75rem;
    border-bottom: 1px solid var(--border);
    color: var(--text-primary); font-size: 1rem; font-weight: 700;
}
.worker-profile-section-title > svg { color: var(--color-primary); }
.worker-profile-subtitle { display: flex; align-items: center; gap: .4rem; margin: 1.2rem 0 .4rem; font-size: .9rem; }
.worker-profile-subtitle svg { color: var(--color-primary); }
.worker-profile-service-link {
    display: inline-flex; align-items: center; gap: .4rem;
    min-height: 40px; padding: .45rem .7rem;
    border: 1px solid var(--border); border-radius: var(--radius-md);
    background: var(--bg-secondary); color: var(--text-secondary);
    font-size: .82rem; font-weight: 600; text-decoration: none;
}
.worker-profile-service-link:hover, .worker-profile-service-link.selected {
    border-color: rgba(234, 88, 12, .4); background: var(--color-primary-subtle); color: var(--color-primary);
}
.worker-profile-review-count { display: inline-flex; align-items: center; justify-content: center; min-width: 24px; height: 24px; padding: 0 .35rem; border-radius: 999px; background: var(--color-primary-subtle); color: var(--color-primary); font-size: .75rem; }
.worker-profile-portfolio img { transition: transform .2s ease; }
.worker-profile-portfolio button:hover img { transform: scale(1.04); }
@media (max-width: 768px) {
    .worker-profile-hero { grid-template-columns: 1fr; }
    .worker-profile-actions { justify-content: flex-start; }
    .worker-profile-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .worker-profile-main { grid-template-columns: 1fr; }
    .worker-profile-about, .worker-profile-portfolio, .worker-profile-reviews, .worker-profile-skills-panel { grid-column: auto; }
}
@media (max-width: 480px) {
    .worker-profile-identity { gap: .85rem; }
    .worker-profile-avatar { width: 64px; height: 64px; flex-basis: 64px; font-size: 1.5rem; }
    .worker-profile-heading h1 { font-size: 1.35rem; }
    .worker-profile-stats { gap: .45rem; }
    .worker-profile-breakdown { grid-template-columns: 1fr; }
    .worker-profile-breakdown strong { grid-column: auto; }
    .worker-profile-panel { padding: 1rem; }
    .worker-profile-actions { display: grid; grid-template-columns: 1fr; }
    .worker-profile-actions .btn { width: 100%; }
}
</style>

<?php include __DIR__ . '/../includes/footer.php'; ?>
