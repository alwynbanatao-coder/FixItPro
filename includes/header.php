<?php
require_once __DIR__ . '/auth.php';
$user = getCurrentUser();
$role = $user['role'] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= e($pageDescription ?? 'Find and book trusted skilled workers near you for plumbing, electrical, cleaning and more.') ?>">
    <title><?= e(($pageTitle ?? 'Find Skilled Workers') . ' — ' . SITE_NAME) ?></title>
    <script>
        (function() {
            var theme = localStorage.getItem('sw-theme');
            if (theme === 'dark') {
                document.documentElement.setAttribute('data-theme', 'dark');
            } else {
                document.documentElement.setAttribute('data-theme', 'light');
            }
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= filemtime(__DIR__.'/../assets/css/main.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/enhancements.css?v=<?= filemtime(__DIR__.'/../assets/css/enhancements.css') ?>">
    <?php if ($role): ?>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/dashboard.css?v=<?= filemtime(__DIR__.'/../assets/css/dashboard.css') ?>">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/dashboard-enhancements.css?v=<?= filemtime(__DIR__.'/../assets/css/dashboard-enhancements.css') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <?php require_once __DIR__ . '/svg_icons.php'; ?>
    <?= $extraHead ?? '' ?>
</head>
<body class="<?= $role ? 'has-sidebar has-mobile-nav' : '' ?>">

<!-- Global Page Loading Indicator -->
<div id="pageLoader" class="page-loader" aria-hidden="true">
    <div class="page-loader-bar"></div>
    <div class="page-loader-spinner"></div>
</div>

<?php if (!$role): ?>
<!-- ── Public Navigation ── -->
<nav class="public-nav" id="mainNav">
    <div class="nav-container">
        <a href="<?= BASE_URL ?>/" class="nav-logo">
            <img src="<?= BASE_URL ?>/assets/uploads/FixitProLogo-removebg-preview.png" alt="FixItPro" style="height: 56px; width: auto; object-fit: contain;">
        </a>
        <ul class="nav-links" id="navLinks">
            <li><a href="<?= BASE_URL ?>/#services">Services</a></li>
            <li><a href="<?= BASE_URL ?>/#how-it-works">How It Works</a></li>
            <li><a href="<?= BASE_URL ?>/#about">About</a></li>
            <li class="mobile-nav-auth"><a href="<?= BASE_URL ?>/login.php" class="btn btn-ghost btn-sm" style="width:100%;text-align:center;">Log In</a></li>
            <li class="mobile-nav-auth"><a href="<?= BASE_URL ?>/register.php" class="btn btn-primary btn-sm" style="width:100%;text-align:center;">Get Started</a></li>
        </ul>
        <div class="nav-actions">
            <button class="icon-btn theme-toggle" id="themeToggle" aria-label="Toggle light and dark mode" title="Toggle theme">
                <svg id="themeIconMoon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                </svg>
                <svg id="themeIconSun" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="display:none">
                    <circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>
                </svg>
            </button>
            <a href="<?= BASE_URL ?>/login.php" class="btn btn-ghost">Log In</a>
            <a href="<?= BASE_URL ?>/register.php" class="btn btn-primary">Get Started</a>
        </div>
        <button class="nav-toggle" id="navToggle" aria-label="Toggle menu" aria-expanded="false">
            <span></span><span></span><span></span>
        </button>
    </div>
</nav>
<?php else: ?>
<!-- ── Dashboard: Sidebar + Top Bar ── -->
<?php include __DIR__ . '/sidebar.php'; ?>
<div class="dashboard-wrapper">
    <header class="topbar">
        <button class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle sidebar" aria-expanded="false">
            <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
            </svg>
        </button>
        <div class="topbar-right">
            <?php
            $unread = 0;
            if ($user) {
                $stmt = getDB()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');
                $stmt->execute([$user['id']]);
                $unread = (int)$stmt->fetchColumn();
            }
            ?>
            <button class="icon-btn notif-btn" id="notifBtn" aria-label="Notifications">
                <svg width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                </svg>
                <span class="notif-badge" id="notifBadge" style="<?= $unread > 0 ? '' : 'display:none;' ?>"><?= $unread ?></span>
            </button>
            <button class="icon-btn theme-toggle" id="themeToggle" aria-label="Toggle light and dark mode" title="Toggle theme">
                <svg id="themeIconMoon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
                </svg>
                <svg id="themeIconSun" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="display:none">
                    <circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>
                </svg>
            </button>
            <div class="user-chip">
                <div class="user-avatar-sm"><?= strtoupper(substr($user['name'] ?? 'U', 0, 1)) ?></div>
                <span><?= e(explode(' ', $user['name'] ?? '')[0]) ?></span>
                <a href="<?= BASE_URL ?>/logout.php" class="logout-link" title="Logout">
                    <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
                    </svg>
                </a>
            </div>
        </div>
    </header>
    <main class="dashboard-main">
        <?php if ($user && empty($user['email_verified_at']) && $role !== 'admin'): ?>
        <div class="alert alert-warning alert-persistent" role="alert" style="margin:0 0 1rem;display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;">
            <div>Please verify your email before booking or going online.</div>
            <form method="POST" action="<?= BASE_URL ?>/resend-verification.php" style="margin:0">
                <input type="hidden" name="csrf_token" value="<?= csrf() ?>">
                <button type="submit" class="btn btn-sm btn-primary">Resend verification email</button>
            </form>
        </div>
        <?php endif; ?>
<?php endif; ?>

<script src="<?= BASE_URL ?>/assets/js/app.js?v=<?= filemtime(__DIR__.'/../assets/js/app.js') ?>" defer></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
// Global Image Lightbox
function viewImage(url, title = 'Image View') {
    if (typeof Swal !== 'undefined') {
        Swal.fire({
            title: title,
            imageUrl: url,
            imageAlt: title,
            width: 'auto',
            padding: '1em',
            background: 'var(--bg-card)',
            color: 'var(--text-primary)',
            showConfirmButton: false,
            showCloseButton: true,
            customClass: {
                image: 'swal2-lightbox-img'
            }
        });
    } else {
        window.open(url, '_blank');
    }
}
</script>
<style>
.swal2-lightbox-img { max-height: 80vh !important; object-fit: contain; border-radius: var(--radius-md); }
</style>
<?php if ($role): ?>
<script>
window.APP_BASE_URL = <?= json_encode(BASE_URL, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
window.APP_CSRF_TOKEN = <?= json_encode(csrf()) ?>;
</script>
<script>
window.FIXITPRO_NOTIFICATIONS = <?= json_encode(['latest_id'=>(int)(getDB()->query('SELECT COALESCE(MAX(id),0) FROM notifications WHERE user_id='.(int)$user['id'])->fetchColumn())]) ?>;
</script>
<script src="<?= BASE_URL ?>/assets/js/notification_center.js?v=<?= filemtime(__DIR__ . '/../assets/js/notification_center.js') ?>" defer></script>
<?php endif; ?>
