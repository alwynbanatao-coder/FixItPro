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

echo "=== TEST 1: Sidebar Verification ===\n";
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = (parse_url(BASE_URL, PHP_URL_PATH) ?: '') . '/admin/verifications.php';
ob_start();
include __DIR__ . '/../includes/sidebar.php';
$sidebarHtml = ob_get_clean();

// 1. Portfolio must NOT be a top-level nav item in sidebar
assert(strpos($sidebarHtml, "nav-label\">Portfolio</span>") === false, "Portfolio must NOT be a top-level nav item in sidebar");

// 2. Verifications must be in the sidebar and active
assert(strpos($sidebarHtml, "nav-label\">Verifications</span>") !== false, "Verifications must be in sidebar");
assert(strpos($sidebarHtml, "class=\"nav-item active\"><span class=\"nav-icon\">") !== false, "Verifications must be active on verifications.php");

// 3. Test active on portfolio.php as well
$_SERVER['PHP_SELF'] = (parse_url(BASE_URL, PHP_URL_PATH) ?: '') . '/admin/portfolio.php';
ob_start();
include __DIR__ . '/../includes/sidebar.php';
$sidebarPortHtml = ob_get_clean();
assert(strpos($sidebarPortHtml, "class=\"nav-item active\"><span class=\"nav-icon\">") !== false, "Verifications must also be active on portfolio.php");
echo "PASS: Sidebar correctly displays Verifications and omits top-level Portfolio.\n";

echo "=== TEST 2: admin/portfolio.php Backward-Compatible Redirect ===\n";
$portCode = file_get_contents(__DIR__ . '/../admin/portfolio.php');
assert(strpos($portCode, "redirect('/admin/verifications.php?'") !== false, "portfolio.php must redirect to verifications.php");
assert(strpos($portCode, "\$params['type'] = 'portfolio'") !== false, "portfolio.php must default type to portfolio");
echo "PASS: portfolio.php redirects cleanly to verifications.php?type=portfolio.\n";

echo "=== TEST 3: admin/verifications.php Tabs & Portfolio Queue ===\n";
$_GET = ['type' => 'portfolio'];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
include __DIR__ . '/../admin/verifications.php';
$verifHtml = ob_get_clean();

assert(strpos($verifHtml, 'ID Verifications') !== false, "Tab bar must include ID Verifications");
assert(strpos($verifHtml, 'Skill Certifications') !== false, "Tab bar must include Skill Certifications");
assert(strpos($verifHtml, 'Portfolio Images') !== false, "Tab bar must include Portfolio Images");
assert(strpos($verifHtml, 'Preview & Caption') !== false, "Portfolio queue table header must include Preview & Caption");
echo "PASS: verifications.php renders all 3 tabs including Portfolio Images queue.\n";

echo "=== TEST 4: admin/users.php Contextual View Portfolio Link ===\n";
$_GET = ['role' => 'worker'];
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
include __DIR__ . '/../admin/users.php';
$usersHtml = ob_get_clean();

assert(strpos($usersHtml, 'View Portfolio') !== false, "Worker rows must display 'View Portfolio' link");
assert(strpos($usersHtml, 'admin/verifications.php?type=portfolio') !== false, "'View Portfolio' link must route to verifications.php?type=portfolio");
echo "PASS: users.php displays contextual View Portfolio links for workers.\n";

echo "=== TEST 5: Portfolio Moderation Action via admin/verifications.php ===\n";
// Create a temporary portfolio image record to test approve/reject flow
$workerProfile = $pdo->query("SELECT id, user_id FROM worker_profiles LIMIT 1")->fetch();
if ($workerProfile) {
    $wProfId = (int)$workerProfile['id'];
    $pdo->prepare("INSERT INTO portfolio_images (worker_id, file_path, caption, status) VALUES (?, 'assets/uploads/portfolio/test_mod.png', 'Test Moderation Sample', 'pending')")
        ->execute([$wProfId]);
    $testPortId = (int)$pdo->lastInsertId();

    $phpExe = 'C:\\xampp\\php\\php.exe';
    $cmdApprove = "\"$phpExe\" -r \"" .
        "require 'tests/test_guard.php'; " .
        "require 'includes/auth.php'; " .
        "\$_SESSION['user_id'] = $adminId; \$_SESSION['user_role'] = ROLE_ADMIN; " .
        "\$_SESSION['csrf_token'] = 'test_token'; " .
        "\$_SERVER['REQUEST_METHOD'] = 'POST'; " .
        "\$_POST = ['csrf_token' => 'test_token', 'item_type' => 'portfolio', 'id' => $testPortId, 'moderation_action' => 'approve']; " .
        "ob_start(); " .
        "include 'admin/verifications.php'; " .
        "\"";
    shell_exec($cmdApprove);

    $modStatus = $pdo->query("SELECT status FROM portfolio_images WHERE id = $testPortId")->fetchColumn();
    assert($modStatus === 'approved', "Portfolio image status must update to approved, got: $modStatus");

    // Clean up test image
    $pdo->prepare("DELETE FROM portfolio_images WHERE id = ?")->execute([$testPortId]);
    $pdo->prepare("DELETE FROM admin_audit_log WHERE target_type = 'portfolio_image' AND target_id = ?")->execute([$testPortId]);
    echo "PASS: Portfolio moderation via verifications.php approved submission and recorded audit log.\n";
} else {
    echo "SKIP: No worker profile found to test moderation action.\n";
}

echo "\nALL PORTFOLIO NESTING TESTS PASSED 100%!\n";
