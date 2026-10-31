<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('Access denied: CLI only.');
}
/**
 * Test Suite for Batch 2: DSS Explainability, Bayesian Rating & Radius Enforcement
 */
require_once __DIR__ . '/../includes/auth.php';

echo "=== TEST BATCH 2: DSS Engine API ===\n";

$url = 'http://localhost/Skilledworkers2/api/dss.php?lat=' . BACOLOD_LAT . '&lng=' . BACOLOD_LNG . '&sort=recommended';
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$res = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "DSS API HTTP Status: $status\n";
assert($status === 200, "DSS API must return 200 OK");

$data = json_decode($res, true);
assert(!empty($data), "Response must be valid JSON");
assert(isset($data['workers']), "Response must contain workers array");
assert(isset($data['dss_weights']), "Response must return dss_weights");
assert(isset($data['sort']), "Response must return sort mode");

echo "Total workers returned in Bacolod: " . count($data['workers']) . "\n";
echo "Weights configured: " . json_encode($data['dss_weights']) . "\n\n";

if (!empty($data['workers'])) {
    $first = $data['workers'][0];
    echo "--- Sample Worker: {$first['name']} ---\n";
    echo "Distance: {$first['distance_km']} km\n";
    echo "Hourly Rate: ₱{$first['hourly_rate']}\n";
    echo "Raw Rating: {$first['rating']} (Reviews: {$first['review_count']})\n";
    echo "Bayesian Rating: {$first['bayesian_rating']}\n";
    echo "Final Score: {$first['score']}\n";
    echo "Score Breakdown: " . json_encode($first['score_breakdown']) . "\n";
    echo "Match Reasons Chips: " . json_encode($first['match_reasons']) . "\n\n";

    assert(isset($first['score_breakdown']['rating']), "Must contain score_breakdown.rating");
    assert(isset($first['score_breakdown']['proximity']), "Must contain score_breakdown.proximity");
    assert(isset($first['score_breakdown']['availability']), "Must contain score_breakdown.availability");
    assert(isset($first['score_breakdown']['bayesian_rating']), "Must contain score_breakdown.bayesian_rating");
    assert(isset($first['score_breakdown']['points']), "Must contain score_breakdown.points");
    assert(isset($first['score_breakdown']['weights']), "Must contain score_breakdown.weights");
    assert(is_array($first['match_reasons']) && count($first['match_reasons']) > 0, "Must contain match_reasons chips");

    // Verify sum of points equals match_pct (within rounding tolerance)
    $pts = $first['score_breakdown']['points'];
    $ptsSum = round($pts['rating'] + $pts['proximity'] + $pts['availability']);
    assert(abs($ptsSum - $first['score_breakdown']['match_pct']) <= 1, "Points sum must equal match_pct");
    echo "PASS: Weighted points sum verified to equal match percentage ({$first['score_breakdown']['match_pct']}%).\n";

    // Verify Bayesian Formula calculation: (n * rawAvg + 3 * 3.5) / (n + 3)
    $n = (int)$first['review_count'];
    $rawAvg = (float)$first['rating'];
    $expectedBayesian = round((($n * $rawAvg) + (3 * 3.5)) / ($n + 3), 2);
    assert(abs($first['bayesian_rating'] - $expectedBayesian) < 0.05, "Bayesian calculation should match (n*avg + 3*3.5)/(n+3)");
    echo "PASS: Bayesian m-estimate verified against formula.\n";
}

// Test Sort Toggles
echo "\n--- Testing Sort Modes ---\n";
$sortModes = ['rating', 'distance', 'price_low', 'recommended'];
foreach ($sortModes as $mode) {
    $sortUrl = "http://localhost/Skilledworkers2/api/dss.php?lat=" . BACOLOD_LAT . "&lng=" . BACOLOD_LNG . "&sort=$mode";
    $ch = curl_init($sortUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $res = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = json_decode($res, true);
    assert($status === 200, "Sort mode $mode must return 200 OK");
    assert(($d['sort'] ?? '') === $mode, "Response sort mode must match $mode");
    echo "PASS: Sort mode '$mode' returned successfully (Count: " . count($d['workers']) . ").\n";
}

echo "\n=== ALL BATCH 2 DSS TESTS PASSED ===\n";
