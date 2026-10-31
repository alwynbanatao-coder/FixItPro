<?php
require_once __DIR__ . '/auth.php';
$role = $_SESSION['user_role'] ?? null;
$currentPath = $_SERVER['PHP_SELF'] ?? '';

if (!function_exists('navItem')) {
    function navItem(string $href, string $icon, string $label, string $currentPath, array $extraActivePaths = []): string {
        // Extract the path portion from $href (strip scheme+host if present, keep from / onward)
        $hrefPath = parse_url($href, PHP_URL_PATH) ?? $href;
        $isCurrentPage = rtrim($currentPath, '/') === rtrim($hrefPath, '/');
        $isActive = $isCurrentPage;
        if (!$isActive && !empty($extraActivePaths)) {
            foreach ($extraActivePaths as $extra) {
                $extraPath = parse_url($extra, PHP_URL_PATH) ?? $extra;
                if (rtrim($currentPath, '/') === rtrim($extraPath, '/')) {
                    $isActive = true;
                    break;
                }
            }
        }
        $active = $isActive ? 'active' : '';
        $current = $isCurrentPage ? ' aria-current="page"' : '';
        return "<li><a href=\"$href\" class=\"nav-item $active\"$current><span class=\"nav-icon\">$icon</span><span class=\"nav-label\">$label</span></a></li>";
    }
}
?>
<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <a href="<?= BASE_URL ?>/" class="nav-logo">
            <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" style="height: 56px; width: auto; object-fit: contain;">
        </a>
        <button class="sidebar-close" id="sidebarClose" aria-label="Close sidebar"><?= svgIcon('x-mark', 18) ?></button>
    </div>

    <nav class="sidebar-nav">
        <ul>
        <?php if ($role === ROLE_CUSTOMER): ?>
            <?= navItem(BASE_URL . '/customer/dashboard.php',  svgIcon('home', 18), 'Dashboard',       $currentPath) ?>
            <?= navItem(BASE_URL . '/customer/profile.php',    svgIcon('user', 18), 'My Profile',      $currentPath) ?>
            <?= navItem(BASE_URL . '/customer/book.php',       svgIcon('clipboard', 18), 'Book Service',     $currentPath) ?>
            <?= navItem(BASE_URL . '/customer/history.php',    svgIcon('time', 18), 'Booking History',  $currentPath) ?>

        <?php elseif ($role === ROLE_WORKER): ?>
            <?= navItem(BASE_URL . '/worker/dashboard.php',    svgIcon('home', 18), 'Dashboard',       $currentPath) ?>
            <?= navItem(BASE_URL . '/worker/profile.php',      svgIcon('user', 18), 'My Profile',      $currentPath) ?>
            <?= navItem(BASE_URL . '/worker/verification.php', svgIcon('shield', 18), 'Verification',    $currentPath) ?>
            <?= navItem(BASE_URL . '/worker/calendar.php',     svgIcon('calendar', 18), 'Schedule',        $currentPath) ?>
            <?= navItem(BASE_URL . '/worker/reports.php',      svgIcon('chart', 18), 'Reports & Reviews', $currentPath) ?>

        <?php elseif ($role === ROLE_ADMIN): ?>
            <?= navItem(BASE_URL . '/admin/dashboard.php',     svgIcon('chart', 18), 'Dashboard',             $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/users.php',         svgIcon('users', 18), 'Users',                 $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/bookings.php',      svgIcon('clipboard', 18), 'Bookings',          $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/categories.php',    svgIcon('wrench', 18), 'Categories',            $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/verifications.php', svgIcon('checkmark', 18), 'Verifications',    $currentPath, [BASE_URL . '/admin/portfolio.php', '/admin/portfolio.php']) ?>
            <?= navItem(BASE_URL . '/admin/system_check.php',  svgIcon('checkmark', 18), 'System check',       $currentPath) ?>
            <?= navItem(BASE_URL . '/admin/complaints.php',    svgIcon('siren', 18), 'Complaints & Disputes', $currentPath, [BASE_URL . '/admin/reviews.php', '/admin/reviews.php']) ?>
            <?= navItem(BASE_URL . '/admin/account_deletion_requests.php', svgIcon('users', 18), 'Account requests', $currentPath) ?>
        <?php endif; ?>
        </ul>
    </nav>

    <div class="sidebar-footer">
        <a href="<?= BASE_URL ?>/logout.php" class="nav-item logout-nav">
            <span class="nav-icon"><?= svgIcon('door', 18) ?></span>
            <span class="nav-label">Logout</span>
        </a>
    </div>
</aside>
<div class="sidebar-overlay" id="sidebarOverlay"></div>
