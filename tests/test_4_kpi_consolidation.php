<?php

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/auth.php';

$_SESSION['user_id'] = 1;
$_SESSION['user_role'] = ROLE_ADMIN;
$_SERVER['REQUEST_METHOD'] = 'GET';

ob_start();
include __DIR__ . '/../admin/dashboard.php';
$html = ob_get_clean();

// Check for the 4 consolidated KPI cards
assert(strpos($html, 'Gross Revenue / Volume') !== false, "Gross Revenue / Volume card must exist");
assert(strpos($html, 'Total Bookings') !== false, "Total Bookings card must exist");
assert(strpos($html, 'Action Required') !== false, "Action Required card must exist");
assert(strpos($html, 'Active Workers / Users') !== false, "Active Workers / Users card must exist");

// Check that the old redundant cards are removed
assert(strpos($html, 'Awaiting Review') === false, "Redundant Awaiting Review card must be removed");
assert(strpos($html, 'Workers to Verify') === false, "Redundant Workers to Verify card must be removed");

// Count the number of kpi-card elements inside the first kpi-grid
$gridStart = strpos($html, '4 High-Impact Consolidated KPI Cards');
$gridEnd = strpos($html, 'Charts Row', $gridStart);
$gridHtml = substr($html, $gridStart, $gridEnd - $gridStart);
$cardCount = substr_count($gridHtml, 'class="kpi-card"');
echo "Found {$cardCount} KPI cards in top row.\n";
assert($cardCount === 4, "Expected exactly 4 KPI cards in top row, found {$cardCount}");

echo "ALL 4-KPI CONSOLIDATION CHECKS PASSED 100%!\n";
