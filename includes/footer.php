<?php
require_once __DIR__ . '/auth.php';
$role = $_SESSION['user_role'] ?? null;
?>
<?php if ($role): ?>
    </main><!-- /.dashboard-main -->
</div><!-- /.dashboard-wrapper -->

<!-- ── Mobile Bottom Navigation Bar (Airbnb / TaskRabbit Style) ── -->
<?php
$currentScript = $_SERVER['PHP_SELF'] ?? '';
$isCustomer = ($role === ROLE_CUSTOMER);
$isWorker = ($role === ROLE_WORKER);
$isAdmin = ($role === ROLE_ADMIN);

$isCustomerHistoryActive = str_ends_with($currentScript, 'history.php')
  || str_ends_with($currentScript, 'tracking.php')
  || str_ends_with($currentScript, 'reviews.php');

$isWorkerHomeActive = str_ends_with($currentScript, 'dashboard.php');
$isWorkerReportsActive = str_ends_with($currentScript, 'reports.php')
  || str_ends_with($currentScript, 'reviews.php');

$isAdminBookingsActive = str_ends_with($currentScript, 'bookings.php')
  || str_ends_with($currentScript, 'complaints.php');
?>
<nav class="mobile-bottom-nav" aria-label="Mobile navigation">
  <?php if ($isCustomer): ?>
    <a href="<?= BASE_URL ?>/customer/dashboard.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'dashboard.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'dashboard.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('home', 20) ?></span>
      <span>Home</span>
    </a>
    <a href="<?= BASE_URL ?>/customer/history.php" class="mobile-bottom-item <?= $isCustomerHistoryActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'history.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('clipboard', 20) ?></span>
      <span>Bookings</span>
    </a>
    <a href="<?= BASE_URL ?>/customer/book.php" class="mobile-bottom-item primary-cta <?= str_ends_with($currentScript, 'book.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'book.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('plus', 20) ?></span>
      <span>Book Now</span>
    </a>
    <button type="button" class="mobile-bottom-item" id="mobileMenuBtn" aria-label="Open menu drawer">
      <span class="mobile-bottom-icon">
        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
        </svg>
      </span>
      <span>Menu</span>
    </button>
  <?php elseif ($isWorker): ?>
    <a href="<?= BASE_URL ?>/worker/dashboard.php" class="mobile-bottom-item <?= $isWorkerHomeActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'dashboard.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('home', 20) ?></span>
      <span>Home</span>
    </a>
    <a href="<?= BASE_URL ?>/worker/calendar.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'calendar.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'calendar.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('calendar', 20) ?></span>
      <span>Schedule</span>
    </a>
    <a href="<?= BASE_URL ?>/worker/reports.php" class="mobile-bottom-item <?= $isWorkerReportsActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'reports.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('chart', 20) ?></span>
      <span>Reports</span>
    </a>
    <button type="button" class="mobile-bottom-item" id="mobileMenuBtn" aria-label="Open menu drawer">
      <span class="mobile-bottom-icon">
        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
        </svg>
      </span>
      <span>Menu</span>
    </button>
  <?php elseif ($isAdmin): ?>
    <a href="<?= BASE_URL ?>/admin/dashboard.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'dashboard.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'dashboard.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('chart', 20) ?></span>
      <span>Dashboard</span>
    </a>
    <a href="<?= BASE_URL ?>/admin/bookings.php" class="mobile-bottom-item <?= $isAdminBookingsActive ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'bookings.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('clipboard', 20) ?></span>
      <span>Bookings</span>
    </a>
    <a href="<?= BASE_URL ?>/admin/users.php" class="mobile-bottom-item <?= str_ends_with($currentScript, 'users.php') ? 'active' : '' ?>" <?= str_ends_with($currentScript, 'users.php') ? 'aria-current="page"' : '' ?>>
      <span class="mobile-bottom-icon"><?= svgIcon('users', 20) ?></span>
      <span>Users</span>
    </a>
    <button type="button" class="mobile-bottom-item" id="mobileMenuBtn" aria-label="Open menu drawer">
      <span class="mobile-bottom-icon">
        <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
          <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
        </svg>
      </span>
      <span>Menu</span>
    </button>
  <?php endif; ?>
</nav>
<?php else: ?>
<!-- ── Public Footer ── -->
<footer class="site-footer">
    <div class="footer-container">
        <div class="footer-brand">
            <a href="<?= BASE_URL ?>/" class="nav-logo">
                <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" style="height: 56px; width: auto; object-fit: contain;">
            </a>
            <p>Connecting verified skilled workers with homeowners across Bacolod City.</p>
        </div>
        <div class="footer-links">
            <div class="footer-col">
                <h4>Services</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/customer/book.php">Plumbing</a></li>
                    <li><a href="<?= BASE_URL ?>/customer/book.php">Electrical</a></li>
                    <li><a href="<?= BASE_URL ?>/customer/book.php">Appliance Repair</a></li>
                    <li><a href="<?= BASE_URL ?>/customer/book.php">Carpentry & Works</a></li>
                </ul>
            </div>
            <div class="footer-col">
                <h4>Platform</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/#services">All Services</a></li>
                    <li><a href="<?= BASE_URL ?>/#how-it-works">How It Works</a></li>
                    <li><a href="<?= BASE_URL ?>/#about">About FixItPro</a></li>
                    <li><a href="<?= BASE_URL ?>/register.php?role=worker">Become a Worker</a></li>
                </ul>
            </div>
            <div class="footer-col">
                <h4>Coverage</h4>
                <ul>
                    <li><span style="color:var(--text-muted);font-size:0.85rem;">Bacolod City, Negros Occidental</span></li>
                    <li><span style="color:var(--text-muted);font-size:0.85rem;">61 Barangays Supported</span></li>
                    <li><a href="<?= BASE_URL ?>/customer/book.php" style="color:var(--color-primary);font-size:0.85rem;font-weight:600;">Check Availability →</a></li>
                </ul>
            </div>
            <div class="footer-col">
                <h4>Legal</h4>
                <ul>
                    <li><a href="<?= BASE_URL ?>/privacy.php">Privacy Policy</a></li>
                    <li><a href="<?= BASE_URL ?>/terms.php">Terms of Service</a></li>
                </ul>
            </div>
        </div>
    </div>
    <div class="footer-bottom">
        <p>&copy; <?= date('Y') ?> <?= SITE_NAME ?>. All rights reserved.</p>
    </div>
</footer>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<?php
// Pass any pending flash messages to JS as Swal toasts
$flashMessages = [];
foreach (['success','error','info','warning'] as $k) {
    $msg = $_SESSION['flash'][$k] ?? null;
    if ($msg) {
        $flashMessages[] = ['type' => $k, 'message' => $msg];
        unset($_SESSION['flash'][$k]);
    }
}
if ($flashMessages): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const flashData = <?= json_encode($flashMessages) ?>;
    const isLight = document.documentElement.getAttribute('data-theme') === 'light';
    const SwalToast = Swal.mixin({
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 4000,
        timerProgressBar: true,
        background: isLight ? '#FFFFFF' : '#171E2E',
        color: isLight ? '#0F172A' : '#F1F5F9',
        iconColor: undefined,
        customClass: {
            popup: 'swal2-toast'
        }
    });
    flashData.forEach(f => {
        SwalToast.fire({ icon: f.type, title: f.message });
    });
});
</script>
<?php endif; ?>
</body>
</html>
