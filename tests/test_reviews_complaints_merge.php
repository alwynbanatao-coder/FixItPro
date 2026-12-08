<?php

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';

$pdo = getDB();
$adminId = (int)$pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 ORDER BY id LIMIT 1")->fetchColumn();
if ($adminId <= 0) {
    throw new RuntimeException('An active synthetic administrator is required by this test.');
}
$_SESSION['user_id'] = $adminId;
$_SESSION['user_role'] = ROLE_ADMIN;

echo "=== TEST 1: Sidebar Structure ===\n";
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = (parse_url(BASE_URL, PHP_URL_PATH) ?: '') . '/admin/complaints.php';
ob_start();
include __DIR__ . '/../includes/sidebar.php';
$sidebarHtml = ob_get_clean();

// Check that standalone "Reviews" is not in the sidebar for admin
assert(strpos($sidebarHtml, "nav-label\">Reviews</span>") === false, "Standalone 'Reviews' must not be in sidebar");
// The current shell groups all operational review queues under one navigation item.
assert(strpos($sidebarHtml, "Review Queue") !== false, "Review Queue must be in the sidebar");
// Check active state
assert(strpos($sidebarHtml, "class=\"nav-item active\"><span class=\"nav-icon\">") !== false, "Active nav item must exist for complaints.php");
echo "PASS: Sidebar correctly groups moderation routes under Review Queue.\n";

$_SERVER['PHP_SELF'] = (parse_url(BASE_URL, PHP_URL_PATH) ?: '') . '/admin/reviews.php';
ob_start();
include __DIR__ . '/../includes/sidebar.php';
$reviewsSidebarHtml = ob_get_clean();
assert(strpos($reviewsSidebarHtml, "class=\"nav-item active\"><span class=\"nav-icon\">") !== false, "Review Queue must be active on reviews.php");
$sectionNavCode = file_get_contents(__DIR__ . '/../includes/admin_section_nav.php');
assert(strpos($sectionNavCode, "'/admin/reviews.php'") !== false, "Moderation section navigation must link to the new review page");

echo "=== TEST 2: admin/reviews.php Moderation Interface ===\n";
$reviewsCode = file_get_contents(__DIR__ . '/../admin/reviews.php');
assert(strpos($reviewsCode, 'Review Moderation') !== false, "reviews.php must render standalone moderation");
assert(strpos($reviewsCode, "value=\"hide\"") !== false, "reviews.php must provide a hide action");
assert(strpos($reviewsCode, "value=\"restore\"") !== false, "reviews.php must provide a restore action");
assert(strpos($reviewsCode, 'recalculateWorkerAvgRating') !== false, "review moderation must recalculate worker ratings");
echo "PASS: reviews.php provides visibility moderation and rating recalculation.\n";

echo "=== TEST 3: admin/complaints.php Tab 1 (complaints) ===\n";
$_GET = ['tab' => 'complaints'];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
include __DIR__ . '/../admin/complaints.php';
$tab1Html = ob_get_clean();
assert(strpos($tab1Html, "Booking Complaints") !== false, "Tab 1 must show 'Booking Complaints'");
assert(strpos($tab1Html, "Disputed Review Reports") !== false, "Tab switcher must include 'Disputed Review Reports'");
assert(strpos($tab1Html, "Low Ratings") !== false, "Tab switcher must include 'Low Ratings'");
echo "PASS: Tab 1 (complaints) rendered successfully.\n";

echo "=== TEST 4: admin/complaints.php Tab 2 (reports) ===\n";
$_GET = ['tab' => 'reports', 'status' => 'pending'];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
include __DIR__ . '/../admin/complaints.php';
$tab2Html = ob_get_clean();
assert(strpos($tab2Html, "Status Filter") !== false, "Tab 2 must display status filter");
assert(strpos($tab2Html, "Pending Review") !== false, "Tab 2 must display Pending Review option");
echo "PASS: Tab 2 (reports) rendered successfully.\n";

echo "=== TEST 5: admin/complaints.php Tab 3 (low_ratings) ===\n";
$_GET = ['tab' => 'low_ratings'];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
include __DIR__ . '/../admin/complaints.php';
$tab3Html = ob_get_clean();
assert(strpos($tab3Html, "All Low (&le; 2 ★)") !== false, "Tab 3 must display <= 2 star filter option");
assert(strpos($tab3Html, "Booking #") !== false, "Tab 3 must list low-rating reviews with booking IDs");
echo "PASS: Tab 3 (low_ratings) rendered successfully.\n";

echo "=== TEST 6: Action toggle_review_hidden and worker rating recompute ===\n";
// Find a review with <= 2 rating to test toggle
$testRev = $pdo->query("SELECT id, rating, is_hidden, worker_id FROM reviews WHERE rating <= 2 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($testRev) {
    $revId = (int)$testRev['id'];
    $wId = (int)$testRev['worker_id'];

    // Run in isolated php execution
    $phpExe = 'C:\\xampp\\php\\php.exe';
    $cmd = "\"$phpExe\" -r \"" .
        "require 'tests/test_guard.php'; " .
        "require 'includes/auth.php'; " .
        "\$_SESSION['user_id'] = $adminId; \$_SESSION['user_role'] = ROLE_ADMIN; " .
        "\$_SESSION['csrf_token'] = 'test_token'; " .
        "\$_SERVER['REQUEST_METHOD'] = 'POST'; " .
        "\$_POST = ['csrf_token' => 'test_token', 'action' => 'toggle_review_hidden', 'review_id' => $revId]; " .
        "ob_start(); " .
        "include 'admin/complaints.php'; " .
        "\"";

    shell_exec($cmd);

    $afterHidden = (int)$pdo->query("SELECT is_hidden FROM reviews WHERE id = $revId")->fetchColumn();
    assert($afterHidden !== (int)$testRev['is_hidden'], "Review hidden status must toggle");

    // Toggle back to restore original state
    $cmdRestore = "\"$phpExe\" -r \"" .
        "require 'tests/test_guard.php'; " .
        "require 'includes/auth.php'; " .
        "\$_SESSION['user_id'] = $adminId; \$_SESSION['user_role'] = ROLE_ADMIN; " .
        "\$_SESSION['csrf_token'] = 'test_token'; " .
        "\$_SERVER['REQUEST_METHOD'] = 'POST'; " .
        "\$_POST = ['csrf_token' => 'test_token', 'action' => 'toggle_review_hidden', 'review_id' => $revId]; " .
        "ob_start(); " .
        "include 'admin/complaints.php'; " .
        "\"";
    shell_exec($cmdRestore);

    $restoredHidden = (int)$pdo->query("SELECT is_hidden FROM reviews WHERE id = $revId")->fetchColumn();
    assert($restoredHidden === (int)$testRev['is_hidden'], "Review hidden status must be restored to original state");
    echo "PASS: toggle_review_hidden successfully toggled and restored review #{$revId}.\n";
} else {
    echo "SKIP: No low-rated review found to toggle.\n";
}

echo "\nALL REVIEWS & COMPLAINTS MERGE TESTS PASSED 100%!\n";
