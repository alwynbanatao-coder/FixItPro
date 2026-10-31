<?php

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';

$_SESSION['user_id'] = 1;
$_SESSION['user_role'] = ROLE_ADMIN;
$_SERVER['REQUEST_METHOD'] = 'GET';

$pdo = getDB();
$admin = $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$admin) {
    throw new RuntimeException('An active synthetic administrator is required by this test.');
}
$adminId = (int)$admin['id'];
$_SESSION['user_id'] = $adminId;
$pdo->prepare("
    INSERT INTO admin_audit_log (admin_id,action,target_type,target_id,reason)
    VALUES (?,'booking.billing_adjustment','booking',1,'Synthetic audit rendering fixture.')
")->execute([$adminId]);
$fixtureAuditId = (int)$pdo->lastInsertId();

echo "=== TEST 1: Helper Functions ===\n";
$actionDetails = getAuditActionDetails('booking.billing_adjustment');
assert($actionDetails['label'] === 'Billing Adjusted', "Expected 'Billing Adjusted'");
assert($actionDetails['badge'] === 'badge-info', "Expected badge-info");

$actionApproved = getAuditActionDetails('verification.approved');
assert($actionApproved['label'] === 'Worker Approved', "Expected 'Worker Approved'");

$cleanReason = formatAuditReason('Approved Option A billing fix: reset multi-day elapsed time to standard 2.0h / ₱700.00');
assert(strpos($cleanReason, 'Option A') === false, "Developer jargon must be stripped by formatAuditReason");
assert(strpos($cleanReason, 'Billing adjustment finalized:') !== false, "Reason must be formalized");
echo "PASS: Helper functions format actions and sanitize reasons accurately.\n";

echo "=== TEST 2: Database Sanitization ===\n";
$countOptionA = (int)$pdo->query("SELECT COUNT(*) FROM admin_audit_log WHERE reason LIKE '%Option A%'")->fetchColumn();
assert($countOptionA === 0, "Database must not contain any '%Option A%' notes, found {$countOptionA}");
echo "PASS: Database admin_audit_log has zero developer fix jargon.\n";

echo "=== TEST 3: Dashboard Rendering of System Audit Log ===\n";
ob_start();
include __DIR__ . '/../admin/dashboard.php';
$html = ob_get_clean();

// Check title
assert(strpos($html, 'System Audit Log') !== false, "Dashboard must contain 'System Audit Log'");
assert(strpos($html, 'Recent Administrative Actions') === false, "Dashboard must NOT contain 'Recent Administrative Actions'");

// Check formal event labels
assert(strpos($html, 'Billing Adjusted') !== false, "Rendered table must display 'Billing Adjusted'");
assert(strpos($html, 'Option A billing fix') === false, "Rendered table must NOT display 'Option A billing fix'");

// Check table columns
assert(strpos($html, '<th>Event</th>') !== false, "Table header must have 'Event'");
assert(strpos($html, '<th>Target Entity</th>') !== false, "Table header must have 'Target Entity'");
assert(strpos($html, '<th>Operational Summary / Notes</th>') !== false, "Table header must have 'Operational Summary / Notes'");

echo "PASS: Dashboard renders System Audit Log with formal business event badges and sanitized notes.\n";
$pdo->prepare('DELETE FROM admin_audit_log WHERE id=?')->execute([$fixtureAuditId]);

echo "\nALL SYSTEM AUDIT LOG FORMALIZATION TESTS PASSED 100%!\n";
