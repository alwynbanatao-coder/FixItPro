<?php
require_once __DIR__ . '/../includes/auth.php';
// Publicly accessible for visitors to explore worker qualifications
$user = getCurrentUser();
$pdo  = getDB();

$workerId = (int)($_GET['id'] ?? 0);

// Fetch worker profile (without private home address)
$stmt = $pdo->prepare("
        SELECT u.name, u.avatar, u.is_verified, wp.*,
          (SELECT COUNT(*) FROM bookings b WHERE b.worker_id=u.id AND b.status='completed') AS total_jobs,
          COALESCE((SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id=u.id AND r.is_hidden=0), wp.avg_rating, 0.00) AS avg_rating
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
$availabilityLabel = $isBusy ? 'Busy — Book for Another Date' : ($isOnline ? 'Online — Choose an Appointment' : ($acceptsAdvance ? 'Offline — Advance Booking' : 'Unavailable — Not Accepting Bookings'));
$canRequestBooking = $isOnline || $acceptsAdvance;

// Fetch approved worker certifications
$certListStmt = $pdo->prepare("
    SELECT cert_name, issuing_body
    FROM worker_certifications
    WHERE worker_id = ? AND status = 'approved'
    ORDER BY created_at DESC
");
$certListStmt->execute([$worker['id']]);
$approvedCerts = $certListStmt->fetchAll();

// Fetch categories this worker offers
$svcStmt = $pdo->prepare("
    SELECT c.id, c.name, c.icon
    FROM worker_services ws
    JOIN categories c ON ws.category_id = c.id
    WHERE ws.worker_id = ? AND c.is_active=1
");
$svcStmt->execute([$worker['id']]);
$services = $svcStmt->fetchAll();
$canRequestBooking = $canRequestBooking && count($services) > 0;
$selectedServiceId = (int)($_GET['category'] ?? 0);
$offeredServiceIds = array_map(static fn($service) => (int)$service['id'], $services);
if (!in_array($selectedServiceId, $offeredServiceIds, true)) {
  // If worker offers only one service, automatically select it to avoid asking again
  $selectedServiceId = count($services) === 1 ? (int)$services[0]['id'] : 0;
}
$bookingUrl = BASE_URL . '/customer/book.php?worker_id=' . (int)$worker['user_id']
  . ($selectedServiceId ? '&category=' . $selectedServiceId : '');

// Fetch portfolio images
$portStmt = $pdo->prepare("SELECT * FROM portfolio_images WHERE worker_id=? AND status='approved' ORDER BY created_at DESC");
$portStmt->execute([$worker['id']]);
$portfolioImages = $portStmt->fetchAll();

// Fetch reviews
$revStmt = $pdo->prepare("
    SELECT r.*, u.name AS customer_name 
    FROM reviews r 
    JOIN users u ON r.customer_id = u.id 
    WHERE r.worker_id = ? AND r.is_hidden = 0 
    ORDER BY r.created_at DESC
");
$revStmt->execute([$worker['user_id']]);
$reviews = $revStmt->fetchAll();

// Review Breakdown
$reviewBreakdown = $pdo->prepare("SELECT AVG(punctuality_rating) AS punctuality, AVG(quality_rating) AS quality, AVG(communication_rating) AS communication FROM reviews WHERE worker_id=? AND is_hidden=0");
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
<main class="worker-profile-page">
  <section class="worker-profile-hero card" aria-labelledby="workerProfileName">
    <div class="worker-profile-identity">
      <div class="worker-profile-avatar">
        <?php if ($avatarUrl): ?>
          <img src="<?= e($avatarUrl) ?>" alt="<?= e($worker['name']) ?>">
        <?php else: ?>
          <?= e(mb_substr($worker['name'], 0, 1)) ?>
        <?php endif; ?>
      </div>
      <div class="worker-profile-heading">
        <div class="worker-profile-badges">
          <?php if ($worker['is_verified']): ?>
            <span class="worker-profile-verified"><?= svgIcon('checkmark', 13) ?> Verified worker</span>
          <?php endif; ?>
          <span class="worker-profile-availability <?= $isBusy ? 'busy' : ($isOnline ? 'online' : ($acceptsAdvance ? 'advance' : 'unavailable')) ?>">
            <span class="worker-profile-status-dot"></span><?= e($availabilityLabel) ?>
          </span>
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
          <?= svgIcon('calendar', 17) ?> <?= $isBusy ? 'Book for Another Date' : ($isOnline ? 'Book Now' : 'Book in Advance') ?>
        </a>
      <?php else: ?>
        <button class="btn btn-secondary" disabled title="Worker is currently not accepting bookings"><?= svgIcon('x-mark', 16) ?> Unavailable</button>
      <?php endif; ?>
      <a href="<?= isLoggedIn() ? BASE_URL . '/customer/dashboard.php' : BASE_URL . '/' ?>" class="btn btn-ghost">← Back</a>
    </div>
    <div class="worker-profile-stats" aria-label="Worker statistics">
      <div><strong><?= (int)($worker['total_jobs'] ?? 0) ?></strong><span>Jobs completed</span></div>
      <div><strong><?= (int)($worker['experience_years'] ?? 0) ?></strong><span>Years experience</span></div>
      <div><strong>₱<?= number_format((float)($worker['hourly_rate'] ?? 0), 0) ?></strong><span>Hourly rate</span></div>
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
        <h2 class="worker-profile-section-title"><?= svgIcon('wrench', 18) ?> Services offered</h2>
        <?php if ($services): ?>
        <div style="display:flex;flex-wrap:wrap;gap:.5rem">
          <?php foreach ($services as $cat): ?>
            <a href="<?= BASE_URL ?>/customer/book.php?worker_id=<?= (int)$worker['user_id'] ?>&category=<?= (int)$cat['id'] ?>" class="worker-profile-service-link <?= $selectedServiceId === (int)$cat['id'] ? 'selected' : '' ?>" title="Book <?= e($worker['name']) ?> for <?= e($cat['name']) ?>"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 16) ?> <?= e($cat['name']) ?><?= $selectedServiceId === (int)$cat['id'] ? ' · Selected' : '' ?></a>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p style="font-size:.875rem;color:var(--text-muted);">No services listed.</p>
        <?php endif; ?>
    </section>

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
                <img src="<?= e($imgUrl) ?>" alt="Portfolio Image" style="width:100%;height:100%;object-fit:cover;">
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
          <div style="margin-top:.75rem;padding:.75rem;border-left:3px solid var(--color-primary);background:rgba(99,102,241,.04);font-size:.85rem;color:var(--text-secondary);border-radius:0 var(--radius-sm) var(--radius-sm) 0;">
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
</main>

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
    background: linear-gradient(135deg, #FB923C, #EA580C 60%, #C2410C);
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
    .worker-profile-about, .worker-profile-portfolio, .worker-profile-reviews { grid-column: auto; }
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
