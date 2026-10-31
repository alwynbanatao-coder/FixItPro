<?php
require_once __DIR__ . '/includes/auth.php';
redirectIfLoggedIn();

$pdo = getDB();
$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();
$stats = $pdo->query('
    SELECT
      (SELECT COUNT(*) FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role="worker" AND u.is_active=1 AND u.is_verified=1) AS workers,
      (SELECT COUNT(*) FROM users u JOIN worker_profiles wp ON wp.user_id = u.id WHERE u.role="worker" AND u.is_active=1 AND u.is_verified=1 AND wp.is_available=1) AS available_workers,
      (SELECT COUNT(*) FROM bookings WHERE status="completed") AS jobs,
      (SELECT ROUND(AVG(rating),1) FROM reviews WHERE is_hidden = 0) AS rating,
      (SELECT COUNT(*) FROM reviews WHERE is_hidden = 0) AS review_count
')->fetch();

$workersQuery = "
    SELECT u.id, u.name, u.avatar, wp.bio, wp.hourly_rate,
           COALESCE((SELECT ROUND(AVG(r.rating), 1) FROM reviews r WHERE r.worker_id = u.id AND r.is_hidden = 0), wp.avg_rating, 0.0) AS avg_rating,
           (SELECT COUNT(*) FROM bookings b WHERE b.worker_id = u.id AND b.status = 'completed') AS total_jobs,
           wp.experience_years,
           (SELECT COUNT(*) FROM reviews WHERE worker_id = u.id AND is_hidden = 0) AS review_count,
           GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ', ') AS services_names,
           GROUP_CONCAT(DISTINCT c.id) AS category_ids,
           MIN(c.id) AS default_cat_id
    FROM users u
    JOIN worker_profiles wp ON wp.user_id = u.id
    LEFT JOIN worker_services ws ON ws.worker_id = wp.id
    LEFT JOIN categories c ON c.id = ws.category_id
    WHERE u.is_active = 1 AND u.is_verified = 1 AND wp.is_available = 1
    GROUP BY u.id
    ORDER BY avg_rating DESC, total_jobs DESC
    LIMIT 6
";
$featuredWorkers = $pdo->query($workersQuery)->fetchAll();

$pageTitle       = 'Find Skilled Workers';
$pageDescription = 'Book trusted plumbers, electricians, cleaners and more near you in minutes.';
include __DIR__ . '/includes/header.php';
?>

<!-- ── Hero ─────────────────────────────────────────────────── -->
<section class="hero" id="home">
  <div class="hero-bg">
    <div class="hero-orb hero-orb-1"></div>
    <div class="hero-orb hero-orb-2"></div>
    <div class="hero-orb hero-orb-3"></div>
  </div>
  <div class="container">
    <div class="hero-layout">
      <div class="hero-content animate-up">
        <div class="hero-eyebrow">
          <?= svgIcon('zap', 18, 'icon-md') ?> Trusted Home Services Platform
        </div>
        <h1>Find <span class="text-gradient">Skilled Workers</span><br>Near You — Instantly</h1>
        <p class="hero-sub">Connect with verified plumbers, electricians, cleaners, and more. Book in minutes, track in real-time.</p>

        <form class="search-bar mb-3" action="<?= BASE_URL ?>/customer/book.php" method="GET" id="heroSearchForm" onsubmit="return validateHeroSearch(this)">
          <select name="category" id="heroServiceSelect" class="form-control" aria-label="Select service">
            <option value="">All Services</option>
            <?php foreach ($categories as $cat): ?>
            <option value="<?= $cat['id'] ?>"><?= e($cat['name']) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="text" name="location" id="heroLocationInput" placeholder="Bacolod City, Barangay..." value="Bacolod City" aria-label="Your location">
          <button type="submit" class="btn btn-primary" id="btnHeroSearch" style="display:inline-flex;align-items:center;gap:6px;">
            <?= svgIcon('search', 16) ?> Find Workers
          </button>
        </form>
        <div style="margin-bottom:1.5rem;">
          <a href="#featured-workers" style="font-size:0.85rem;color:var(--text-muted);text-decoration:none;display:inline-flex;align-items:center;gap:4px;" onmouseover="this.style.color='var(--color-primary)'" onmouseout="this.style.color='var(--text-muted)'">
            <?= svgIcon('user', 14) ?> Browse verified local workers below ↓
          </a>
        </div>

        <div class="hero-stats">
          <div class="stat-item">
            <span class="stat-num" data-count="<?= (int)($stats['workers'] ?? 0) ?>"><?= (int)($stats['workers'] ?? 0) ?></span>
            <span class="stat-label">Verified Bacolod Workers</span>
          </div>
          <div class="stat-item">
            <span class="stat-num" data-count="<?= (int)($stats['jobs'] ?? 0) ?>"><?= (int)($stats['jobs'] ?? 0) ?></span>
            <span class="stat-label">Jobs Completed</span>
          </div>
          <div class="stat-item">
            <span class="stat-num" style="display:inline-flex;align-items:center;gap:.25rem;">
              <?php if ((int)$stats['review_count'] > 0): ?>
                <?= number_format((float)$stats['rating'], 1) ?> <?= svgIcon('star', 24) ?>
              <?php else: ?>
                No reviews yet
              <?php endif; ?>
            </span>
            <span class="stat-label">Customer Rating</span>
          </div>
        </div>
      </div>

      <div class="hero-visual">
        <div class="worker-cards-stack">
          <?php $availCount = (int)($stats['available_workers'] ?? 0); ?>
          <?php foreach (array_slice($featuredWorkers, 0, 3) as $worker): ?>
            <div class="worker-mini-card">
              <div class="worker-avatar">
                <?php if (!empty($worker['avatar'])): ?>
                  <img src="<?= e($worker['avatar']) ?>" alt="" style="width:100%;height:100%;object-fit:cover;border-radius:50%;">
                <?php else: ?>
                  <?= e(mb_substr($worker['name'], 0, 1)) ?>
                <?php endif; ?>
              </div>
              <div class="worker-info">
                <strong><?= e($worker['name']) ?></strong>
                <span><?= e($worker['services_names'] ?: 'Verified local worker') ?></span>
              </div>
              <div class="worker-meta">
                <?php if ((int)$worker['review_count'] > 0): ?>
                  <div class="stars" style="color:var(--color-warning)"><?= renderStarRating((float)$worker['avg_rating'], 5, 14) ?></div>
                  <small><?= number_format((float)$worker['avg_rating'], 1) ?> · <?= (int)$worker['review_count'] ?> <?= (int)$worker['review_count'] === 1 ? 'review' : 'reviews' ?></small>
                <?php else: ?>
                  <small>No reviews yet</small>
                <?php endif; ?>
                <small>Available online</small>
              </div>
            </div>
          <?php endforeach; ?>
          <div class="worker-mini-card" style="border-color:rgba(16,185,129,0.3);background:rgba(16,185,129,0.05)">
            <span style="font-size:.85rem;color:var(--color-secondary);font-weight:600">
              <?= $availCount > 0
                  ? number_format($availCount) . ' verified ' . ($availCount === 1 ? 'worker is' : 'workers are') . ' available online'
                  : 'No verified workers are available online right now' ?>
            </span>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ── Services ─────────────────────────────────────────────── -->
<section class="section" id="services" style="background:var(--bg-secondary)">
  <div class="container">
    <div class="section-header" data-animate>
      <span class="eyebrow">What We Offer</span>
      <h2>Services For Every Home Need</h2>
      <p>From emergency repairs to routine maintenance — we have skilled workers for everything.</p>
    </div>
    <div class="category-grid">
      <?php foreach ($categories as $cat): ?>
      <a href="<?= BASE_URL ?>/customer/book.php?category=<?= $cat['id'] ?>" class="category-card" data-animate>
        <div class="category-icon"><?= getCategoryIconSvg($cat['icon'] ?? '', 32, '', $cat['name'] ?? '') ?></div>
        <h4><?= e($cat['name']) ?></h4>
        <p><?= e($cat['description']) ?></p>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ── Featured Workers ─────────────────────────────────────── -->
<section class="section" id="featured-workers">
  <div class="container">
    <div class="section-header" data-animate>
      <span class="eyebrow">Available Professionals</span>
      <h2>Meet Verified Skilled Workers</h2>
      <p>Explore top-rated local service pros in Bacolod City, check qualifications, and book directly.</p>
    </div>
    
    <div class="worker-card-grid">
      <?php if (!empty($featuredWorkers)): ?>
        <?php foreach ($featuredWorkers as $fw): ?>
        <?php
        $fwAvatar = null;
        if (!empty($fw['avatar'])) {
            $av = $fw['avatar'];
            if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
                $fwAvatar = $av;
            } elseif (str_starts_with($av, 'assets/')) {
                $fwAvatar = BASE_URL . '/' . $av;
            } else {
                $fwAvatar = BASE_URL . '/assets/uploads/avatars/' . $av;
            }
        }
        ?>
        <div class="worker-explore-card" data-animate>
          <div style="display:flex;align-items:center;gap:1rem;margin-bottom:1rem;">
            <div style="width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,var(--color-primary),var(--color-secondary));color:#fff;font-weight:700;font-size:1.4rem;display:flex;align-items:center;justify-content:center;flex-shrink:0;overflow:hidden;border:1px solid var(--border);">
              <?php if ($fwAvatar): ?>
              <img src="<?= e($fwAvatar) ?>" alt="<?= e($fw['name']) ?>" style="width:100%;height:100%;object-fit:cover;">
              <?php else: ?>
              <?= strtoupper(substr($fw['name'], 0, 1)) ?>
              <?php endif; ?>
            </div>
            <div style="flex:1;min-width:0;">
              <h4 style="margin:0;font-size:1.1rem;display:flex;align-items:center;gap:6px;">
                <?= e($fw['name']) ?>
                <span class="badge badge-success" title="Verified Pro" style="padding:2px 6px;font-size:0.7rem;"><?= svgIcon('checkmark', 12) ?> Verified</span>
              </h4>
              <div style="font-size:0.82rem;color:var(--text-muted);display:flex;align-items:center;gap:6px;margin-top:2px;">
                <?php if ((int)($fw['review_count'] ?? 0) > 0): ?>
                  <span style="color:#F59E0B;font-weight:600;display:flex;align-items:center;gap:3px;">
                    <?= svgIcon('star', 13) ?> <?= number_format($fw['avg_rating'], 1) ?>
                  </span>
                  <span>•</span>
                  <span><?= (int)$fw['review_count'] ?> <?= (int)$fw['review_count'] === 1 ? 'review' : 'reviews' ?></span>
                <?php else: ?>
                  <span>No reviews yet</span>
                <?php endif; ?>
                <span>•</span>
                <span style="color:#10B981;font-weight:500;">Bacolod City</span>
              </div>
            </div>
          </div>

          <p style="font-size:0.88rem;color:var(--text-secondary);line-height:1.5;margin-bottom:1rem;flex:1;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;">
            <?= e($fw['bio'] ?: 'Experienced home repair specialist ready to provide dependable service.') ?>
          </p>

          <div style="display:flex;flex-wrap:wrap;gap:0.35rem;margin-bottom:1.25rem;">
            <?php foreach (explode(',', $fw['services_names'] ?? '') as $sName): if (!trim($sName)) continue; ?>
            <span class="badge badge-neutral" style="font-size:0.75rem;padding:0.25rem 0.6rem;"><?= e(trim($sName)) ?></span>
            <?php endforeach; ?>
          </div>

          <div style="display:flex;align-items:center;justify-content:space-between;padding-top:1rem;border-top:1px solid var(--border);">
            <div>
              <span style="font-size:0.72rem;color:var(--text-muted);text-transform:uppercase;">Rate from</span>
              <div style="font-size:1.15rem;font-weight:700;color:var(--text-primary);">₱<?= number_format($fw['hourly_rate'] ?? 0, 0) ?><span style="font-size:0.8rem;font-weight:400;color:var(--text-muted);">/hr</span></div>
            </div>
            <div style="display:flex;gap:0.5rem;">
              <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= $fw['id'] ?>" class="btn btn-ghost btn-sm">View Profile</a>
              <a href="<?= BASE_URL ?>/customer/book.php?worker_id=<?= $fw['id'] ?>&category=<?= (int)$fw['default_cat_id'] ?>" class="btn btn-primary btn-sm">Book Worker</a>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      <?php else: ?>
        <p style="text-align:center;grid-column:1/-1;color:var(--text-muted);padding:2rem;">No workers currently online. Check back shortly!</p>
      <?php endif; ?>
    </div>
  </div>
</section>

<!-- ── How It Works ─────────────────────────────────────────── -->
<section class="section" id="how-it-works">
  <div class="container">
    <div class="section-header" data-animate>
      <span class="eyebrow">Simple 3 Steps</span>
      <h2>How It Works</h2>
      <p>Get your home service booked in under 2 minutes.</p>
    </div>
    <div class="steps-grid">
      <div class="step-card card" data-animate>
        <div class="step-num">1</div>
        <h3>Search a Service</h3>
        <p>Choose a category and enter your location. Our DSS instantly finds the best workers near you.</p>
        <span class="step-arrow">→</span>
      </div>
      <div class="step-card card" data-animate>
        <div class="step-num">2</div>
        <h3>Book a Worker</h3>
        <p>Pick your preferred worker, set the date and time, and confirm your booking in seconds.</p>
        <span class="step-arrow">→</span>
      </div>
      <div class="step-card card" data-animate>
        <div class="step-num">3</div>
        <h3>Get It Done</h3>
        <p>Track your worker in real-time as they travel to you. Rate them when the job is complete.</p>
      </div>
    </div>
  </div>
</section>

<!-- ── Why Choose Us ────────────────────────────────────────── -->
<section class="section" id="about" style="background:var(--bg-secondary)">
<style>
.about-split-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 4rem;
  align-items: center;
}
@media (max-width: 900px) {
  .about-split-grid {
    grid-template-columns: 1fr;
    gap: 2.5rem;
  }
}
</style>
  <div class="container">
    <div class="about-split-grid">
      <div data-animate>
        <span class="eyebrow">Why FixItPro</span>
        <h2 style="margin-top:.5rem;margin-bottom:1.5rem">Built Around Trust &amp; Reliability</h2>
        <div class="features-grid">
          <div class="feature-item">
            <div class="feature-icon"><?= svgIcon('checkmark', 22, 'icon-md') ?></div>
            <div>
              <h4>Verified Workers</h4>
              <p style="font-size:.875rem">Every worker is background-checked and verified by our admin team.</p>
            </div>
          </div>
          <div class="feature-item">
            <div class="feature-icon"><?= svgIcon('pin', 22, 'icon-md') ?></div>
            <div>
              <h4>Real-Time Tracking</h4>
              <p style="font-size:.875rem">Watch your worker travel to you live on the map.</p>
            </div>
          </div>
          <div class="feature-item">
            <div class="feature-icon"><?= svgIcon('zap', 22, 'icon-md') ?></div>
            <div>
              <h4>Smart Matching (DSS)</h4>
              <p style="font-size:.875rem">Our AI ranks workers by rating, distance, and availability.</p>
            </div>
          </div>
          <div class="feature-item">
            <div class="feature-icon"><?= svgIcon('star', 22, 'icon-md') ?></div>
            <div>
              <h4>Ratings &amp; Reviews</h4>
              <p style="font-size:.875rem">Honest reviews from real customers keep quality high.</p>
            </div>
          </div>
        </div>
      </div>
      <div data-animate style="display:flex;justify-content:center">
        <div style="position:relative;width:320px">
          <div class="card" style="position:relative;z-index:2;margin-bottom:1rem">
            <div style="margin-bottom:.75rem"><?= svgIcon('zap', 32, 'icon-lg') ?></div>
            <h4>DSS Recommendation Engine</h4>
            <p style="font-size:.875rem;margin-top:.5rem">Scores workers in real-time using ratings (40%), distance (40%), and availability (20%).</p>
          </div>
          <div class="card" style="position:relative;z-index:2;margin-left:2rem">
            <div style="margin-bottom:.75rem"><?= svgIcon('map', 32, 'icon-lg') ?></div>
            <h4>Geofenced Tracking</h4>
            <p style="font-size:.875rem;margin-top:.5rem">Live location tracking within the Bacolod City boundary polygon with automatic arrival detection.</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ── CTA ───────────────────────────────────────────────────── -->
<section class="cta-section">
  <div class="container">
    <div class="cta-content">
      <h2>Ready to Get Started?</h2>
      <p>Join homeowners across Bacolod City who trust FixItPro for their home service needs.</p>
      <div class="cta-actions">
        <a href="<?= BASE_URL ?>/customer/book.php" class="btn btn-primary btn-lg">Book a Service</a>
        <a href="<?= BASE_URL ?>/register.php?role=worker" class="btn btn-ghost btn-lg" style="border-color:rgba(255,255,255,0.3);color:#fff">Become a Worker</a>
      </div>
    </div>
  </div>
</section>

<script>
function validateHeroSearch(form) {
    const loc = form.location.value.trim();
    if (!loc) {
        form.location.value = 'Bacolod City';
    }
    const btn = document.getElementById('btnHeroSearch');
    if (btn) {
        btn.innerHTML = '<?= addslashes(svgIcon('hourglass', 16)) ?> Searching...';
        btn.disabled = true;
    }
    return true;
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
