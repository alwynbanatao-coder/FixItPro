<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin(ROLE_CUSTOMER);
$user = getCurrentUser();
$pdo  = getDB();

// Fetch categories
$categories = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();

// Active booking (accepted/arrived)
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon,
           u.name AS worker_name, u.phone AS worker_phone,
           wp.avg_rating, b.hourly_rate_snapshot AS hourly_rate
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    JOIN worker_profiles wp ON wp.user_id = u.id
    WHERE b.customer_id = ? AND b.status IN ('accepted','arrived','in_progress')
    ORDER BY b.updated_at DESC LIMIT 1
");
$stmt->execute([$user['id']]);
$activeBooking = $stmt->fetch();

// Recent bookings
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS cat_name, c.icon AS cat_icon, u.name AS worker_name
    FROM bookings b
    JOIN categories c ON b.category_id = c.id
    JOIN users u ON b.worker_id = u.id
    WHERE b.customer_id = ?
    ORDER BY b.created_at DESC LIMIT 5
");
$stmt->execute([$user['id']]);
$recentBookings = $stmt->fetchAll();

$pageTitle = 'Customer Dashboard';
include __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
  <div>
    <h1>Welcome back, <?= e(explode(' ', $user['name'])[0]) ?> <?= svgIcon('wave', 28, 'icon-md') ?></h1>
    <p>Find and book skilled workers near you.</p>
  </div>
  <a href="<?= BASE_URL ?>/customer/book.php" class="btn btn-primary">+ Book a Service</a>
</div>

<!-- Active Booking Banner -->
<?php if ($activeBooking): ?>
<div class="card mb-3 bg-success-subtle">
  <div class="flex-between" style="flex-wrap:wrap;gap:1rem">
    <div style="display:flex;gap:1rem;align-items:center">
      <div style="font-size:2rem;color:var(--color-primary);display:inline-flex;align-items:center;"><?= getCategoryIconSvg($activeBooking['cat_icon'] ?? $activeBooking['cat_name'], 32) ?></div>
      <div>
        <h4 style="color:var(--color-secondary);margin-bottom:0.25rem;">Active: <?= e($activeBooking['cat_name']) ?></h4>
        <?php if ($activeBooking['estimated_duration_hours'] !== null): ?><p>Estimated work: <?= (int)$activeBooking['estimated_duration_hours'] ?> hours · Est. ₱<?= number_format((float)$activeBooking['estimated_labor_cost'], 2) ?></p><?php endif; ?>
        <p style="font-size:.875rem;margin:0;">Worker: <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= $activeBooking['worker_id'] ?>" style="font-weight:600; text-decoration:none; color:var(--text-primary);" onmouseover="this.style.textDecoration='underline'" onmouseout="this.style.textDecoration='none'"><?= e($activeBooking['worker_name']) ?></a>
          · Status: <span data-status="<?= $activeBooking['status'] ?>"><?= ucwords(str_replace('_', ' ', $activeBooking['status'])) ?></span>
        </p>
      </div>
    </div>
    <div style="display:flex;gap:.75rem">
      <a href="<?= BASE_URL ?>/customer/tracking.php?id=<?= $activeBooking['id'] ?>" class="btn btn-primary btn-sm"><?= svgIcon('map', 16, 'icon-sm') ?> Track Worker</a>
      <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $activeBooking['id'] ?>" class="btn btn-ghost btn-sm"><?= svgIcon('message', 16, 'icon-sm') ?> Message</a>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Service Categories -->
<div class="card mb-3">
  <h3 style="margin-bottom:1.25rem">What service do you need?</h3>
  <div class="category-grid">
    <?php foreach ($categories as $cat): ?>
    <a href="<?= BASE_URL ?>/customer/book.php?category=<?= $cat['id'] ?>" class="category-card" style="text-decoration:none">
      <div class="category-icon" style="color:var(--color-primary);"><?= getCategoryIconSvg($cat['icon'] ?? $cat['name'], 32) ?></div>
      <h4><?= e($cat['name']) ?></h4>
    </a>
    <?php endforeach; ?>
  </div>
</div>

<!-- Nearby Workers Map (Full-Width Google Maps Style) -->
<style>
/* Make background of Workers Near You clear so map and street details are visible */
#dashMap .leaflet-layer,
#dashMap .leaflet-tile-pane,
#dashMap .leaflet-tile {
  filter: none !important;
  opacity: 1 !important;
}
[data-theme="dark"] #dashMap .leaflet-container {
  background: #111827 !important;
}
[data-theme="light"] #dashMap .leaflet-container {
  background: #F8FAFC !important;
}
</style>

<div class="card mb-3" style="padding:0;overflow:hidden">
  <div style="padding:0.6rem 0.85rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.5rem;border-bottom:1px solid var(--border);background:var(--bg-card);">
    <div style="display:flex;align-items:center;gap:6px;">
      <span style="color:var(--color-primary);display:inline-flex;"><?= svgIcon('map', 17) ?></span>
      <span style="margin:0;font-size:0.9rem;font-weight:600;color:var(--text-primary);">Workers Near You</span>
      <span class="badge badge-success" style="font-size:0.68rem;padding:2px 6px;font-weight:500;">Bacolod City</span>
    </div>
    <div style="display:flex;align-items:center;gap:0.5rem;">
      <div class="segmented-control" id="dashViewToggle" role="group" aria-label="Toggle worker display mode">
        <button type="button" class="segmented-btn active" id="btnToggleList"><?= svgIcon('clipboard', 14) ?> List</button>
        <button type="button" class="segmented-btn" id="btnToggleMap"><?= svgIcon('map', 14) ?> Map</button>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="btnResetBacolod" title="Reset view to Bacolod City" style="font-size:0.75rem;padding:3px 8px;line-height:1.2;display:none;">
        Center
      </button>
    </div>
  </div>

  <!-- Mobile/Desktop Worker List View -->
  <div id="dashWorkerList" style="padding:1rem;max-height:560px;overflow-y:auto;display:flex;flex-direction:column;gap:0.75rem;">
    <div style="padding:1.5rem;text-align:center;color:var(--text-muted);font-size:0.875rem;">
      Finding verified skilled workers in Bacolod City...
    </div>
  </div>

  <!-- Map View Container -->
  <div id="dashMapContainer" style="display:none;">
    <div id="dashMap" class="skeleton" style="height:55vh;min-height:380px;max-height:700px;border-radius:0;overflow:hidden;width:100%"></div>
  </div>
</div>

<!-- Recent Bookings -->
<div class="card">
    <div class="flex-between mb-2">
      <h3>Recent Bookings</h3>
      <a href="<?= BASE_URL ?>/customer/history.php" class="btn btn-ghost btn-sm">View All</a>
    </div>
    <?php if (empty($recentBookings)): ?>
    <div class="empty-state">
      <div class="empty-state-icon"><?= svgIcon('clipboard', 36) ?></div>
      <h3 class="empty-state-title">No bookings yet</h3>
      <p class="empty-state-text">Your recent service requests will appear here once booked.</p>
      <a href="<?= BASE_URL ?>/customer/book.php" class="btn btn-primary btn-sm">Book a Service</a>
    </div>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:.75rem">
      <?php foreach ($recentBookings as $b): ?>
      <div style="display:flex;align-items:center;justify-content:space-between;padding:.75rem;background:var(--bg-secondary);border-radius:var(--radius-md)">
        <div style="display:flex;align-items:center;gap:.75rem">
          <span style="font-size:1.375rem"><?= getCategoryIconSvg($b['cat_icon'] ?? $b['cat_name'], 24) ?></span>
          <div>
            <div style="font-size:.875rem;font-weight:600;color:var(--text-primary)"><?= e($b['cat_name']) ?></div>
            <div style="font-size:.75rem;color:var(--text-muted)"><a href="<?= BASE_URL ?>/customer/worker_profile.php?id=<?= $b['worker_id'] ?>" style="text-decoration:none; color:inherit;" onmouseover="this.style.textDecoration='underline'" onmouseout="this.style.textDecoration='none'"><?= e($b['worker_name']) ?></a> · <?= date('M d', strtotime($b['scheduled_at'])) ?></div>
          </div>
        </div>
        <span data-status="<?= $b['status'] ?>"><?= ucwords(str_replace('_', ' ', $b['status'])) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

<!-- Leaflet Map for nearby workers -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function() {
  // Bacolod City Center Coordinates (geographic centroid covering all urban & eastern barangays)
  const BACOLOD_CENTER = [10.6680, 122.9980];

  const map = L.map('dashMap', { zoomControl: false }).setView(BACOLOD_CENTER, 12);
  L.control.zoom({ position: 'bottomright' }).addTo(map);

  let currentTileLayer = null;

  // Decorative orientation circle, never a service-eligibility boundary.
  const bacolodCircle = L.circle(BACOLOD_CENTER, {
      radius: 9200,
      color: '#EA580C',
      weight: 2,
      dashArray: '6, 6',
      fillColor: '#EA580C',
      fillOpacity: 0.05
  }).addTo(map).bindPopup('<strong>Map orientation circle</strong><br>Illustrative only. The purple outline shows the mapped city boundary.');

  const cityBoundary = L.polygon(<?= json_encode(getBacolodBoundaryPolygon()) ?>, {color:'#6366F1',weight:2,fillOpacity:0.03})
    .addTo(map).bindTooltip('Bacolod City administrative boundary · © OpenStreetMap contributors');
  // Frame the administrative boundary, not the display circle.
  function fitToBacolod() {
      map.fitBounds(cityBoundary.getBounds().pad(0.04));
  }
  fitToBacolod();

  const resetBtn = document.getElementById('btnResetBacolod');
  if (resetBtn) {
      resetBtn.addEventListener('click', fitToBacolod);
  }

  // Segmented Control (List / Map view)
  const btnToggleList = document.getElementById('btnToggleList');
  const btnToggleMap = document.getElementById('btnToggleMap');
  const workerListEl = document.getElementById('dashWorkerList');
  const mapContainerEl = document.getElementById('dashMapContainer');

  function showListView() {
    btnToggleList?.classList.add('active');
    btnToggleMap?.classList.remove('active');
    if (workerListEl) workerListEl.style.display = 'flex';
    if (mapContainerEl) mapContainerEl.style.display = 'none';
    if (resetBtn) resetBtn.style.display = 'none';
  }

  function showMapView() {
    btnToggleMap?.classList.add('active');
    btnToggleList?.classList.remove('active');
    if (workerListEl) workerListEl.style.display = 'none';
    if (mapContainerEl) mapContainerEl.style.display = 'block';
    if (resetBtn) resetBtn.style.display = 'inline-flex';
    setTimeout(() => {
      map.invalidateSize();
      fitToBacolod();
    }, 80);
  }

  btnToggleList?.addEventListener('click', showListView);
  btnToggleMap?.addEventListener('click', showMapView);

  function updateMapTheme() {
      if (currentTileLayer) {
          map.removeLayer(currentTileLayer);
      }
      
      currentTileLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
        maxZoom: 19
      }).addTo(map);

      currentTileLayer.on('load', () => {
          document.getElementById('dashMap')?.classList.remove('skeleton');
      });
  }

  // Sync theme changes with the map
  document.getElementById('themeToggle')?.addEventListener('click', () => {
    setTimeout(updateMapTheme, 80);
  });

  // Initial load
  updateMapTheme();

  // Handle Geolocation & Nearby Workers within Bacolod
  if (navigator.geolocation) {
    navigator.geolocation.getCurrentPosition(pos => {
      const { latitude: lat, longitude: lng } = pos.coords;

      // User location marker
      L.circleMarker([lat, lng], { radius: 9, color: '#2563EB', fillColor: '#3B82F6', fillOpacity: 0.95, weight: 3 })
        .addTo(map).bindPopup('<?= addslashes(svgIcon("pin", 14)) ?> You are here');

      loadNearbyWorkers(lat, lng);
    }, () => {
      loadNearbyWorkers(BACOLOD_CENTER[0], BACOLOD_CENTER[1]);
    });
  } else {
    loadNearbyWorkers(BACOLOD_CENTER[0], BACOLOD_CENTER[1]);
  }

  function renderWorkerList(workers) {
    if (!workerListEl) return;
    if (!workers || workers.length === 0) {
      workerListEl.innerHTML = '<div style="padding:1.5rem;text-align:center;color:var(--text-muted);font-size:0.875rem;">No workers currently registered in this area.</div>';
      return;
    }
    workerListEl.innerHTML = workers.map(w => {
      const statusClass = w.can_book_immediate ? 'badge-success' : 'badge-neutral';
      const statusText = w.status_label || (w.can_book_immediate ? 'Available Now' : 'Scheduled');
      return `
        <div style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem;padding:0.85rem 1rem;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-lg);box-shadow:var(--shadow-sm);flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:0.85rem;min-width:0;">
            <div style="width:42px;height:42px;border-radius:50%;background:var(--bg-secondary);border:2px solid var(--border);display:flex;align-items:center;justify-content:center;font-weight:700;color:var(--color-primary);font-size:1.1rem;flex-shrink:0;">
              ${escapeMapText((w.name || 'W').charAt(0).toUpperCase())}
            </div>
            <div style="min-width:0;">
              <div style="font-weight:700;color:var(--text-primary);font-size:0.92rem;display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <span>${escapeMapText(w.name)}</span>
                <span class="badge ${statusClass}" style="font-size:0.65rem;padding:2px 6px;">${escapeMapText(statusText)}</span>
              </div>
              <div style="font-size:0.8rem;color:var(--text-muted);margin-top:2px;display:flex;align-items:center;gap:8px;">
                <span>${escapeMapText(w.service)}</span>
                <span>•</span>
                <span style="color:#F59E0B;font-weight:600;display:inline-flex;align-items:center;gap:2px;">
                  ${Number(w.rating).toFixed(1)} <?= addslashes(svgIcon('star', 12)) ?>
                </span>
              </div>
            </div>
          </div>
          <div style="display:flex;align-items:center;gap:0.5rem;margin-left:auto;">
            <a href="<?= BASE_URL ?>/customer/worker_profile.php?id=${Number(w.id)}" class="btn btn-ghost btn-sm" style="min-height:36px;font-size:0.8rem;">
              Profile
            </a>
            <a href="<?= BASE_URL ?>/customer/book.php?worker_id=${Number(w.id)}" class="btn btn-primary btn-sm" style="min-height:36px;font-size:0.8rem;">
              Book
            </a>
          </div>
        </div>
      `;
    }).join('');
  }

  function loadNearbyWorkers(lat, lng) {
    fetch('<?= BASE_URL ?>/api/dss.php?lat=' + lat + '&lng=' + lng + '&category=0')
      .then(r => r.json()).then(data => {
        if (data.error) {
          workerListEl.textContent = data.error;
          return;
        }
        const workers = data.workers || [];
        renderWorkerList(workers);
        workers.forEach(w => {
          if (w.lat && w.lng) {
            const markerColor = w.can_book_immediate ? '#15803D' : (w.accepts_advance_booking ? '#B45309' : '#64748B');
            L.circleMarker([w.lat, w.lng], { radius: 8, color: markerColor, fillColor: markerColor, fillOpacity: 0.9, weight: 2 })
              .addTo(map)
              .bindTooltip(w.status_label || 'Availability not reported', { direction: 'top' })
              .bindPopup('<div style="text-align:center;min-width:150px"><strong>' + escapeMapText(w.name) + '</strong><br><span style="font-size:.8rem">' + escapeMapText(w.service) + '</span><br><span style="font-size:.75rem;font-weight:600">' + escapeMapText(w.status_label) + '</span><br><span style="font-size:.72rem;color:#64748B">Saved service-area pin · straight-line distance</span><br><div style="color:#F59E0B;font-weight:bold;margin-top:4px;font-size:1rem;display:inline-flex;align-items:center;gap:4px;">' + Number(w.rating).toFixed(1) + ' <?= addslashes(svgIcon("star", 14)) ?></div><br><a href="<?= BASE_URL ?>/customer/worker_profile.php?id=' + Number(w.id) + '">View profile</a></div>');
          }
        });
      }).catch(err => {
        console.error(err);
        if (workerListEl) workerListEl.innerHTML = '<div style="padding:1.5rem;text-align:center;color:var(--text-muted);font-size:0.875rem;">Unable to load nearby workers. Please try again.</div>';
      });
  }

  function escapeMapText(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[character]);
  }
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
