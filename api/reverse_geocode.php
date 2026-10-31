<?php
/**
 * Reverse Geocoding Proxy for Bacolod Service Locations
 * Complies with Nominatim usage policy (User-Agent, Referer, caching, rate limiting)
 */
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json');

// 1. Require Authentication
requireLogin();

// 2. Per-User Rate Limiting (Strictly 1 request per second)
$now = microtime(true);
$lastRequest = (float)($_SESSION['last_geocode_time'] ?? 0.0);
if (($now - $lastRequest) < 1.0) {
    http_response_code(429);
    echo json_encode([
        'success' => false,
        'error'   => 'Rate limit exceeded. Please wait at least 1 second between geocoding requests.'
    ]);
    exit;
}
$_SESSION['last_geocode_time'] = $now;

$lat = filter_input(INPUT_GET, 'lat', FILTER_VALIDATE_FLOAT);
$lng = filter_input(INPUT_GET, 'lng', FILTER_VALIDATE_FLOAT);

if ($lat === false || $lng === false || $lat === null || $lng === null) {
    echo json_encode(['success' => false, 'address' => null]);
    exit;
}

// Bacolod bounding box sanity check (approx 10.5 to 10.85 lat, 122.8 to 123.15 lng)
if ($lat < 10.5 || $lat > 10.85 || $lng < 122.8 || $lng > 123.15) {
    echo json_encode(['success' => false, 'address' => null, 'message' => 'Coordinates outside service area']);
    exit;
}

// 3. Cache outside the web root (in system temp directory)
$cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro_geocode_cache';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}

// Cache key based on rounded coords (approx 10m precision)
$cacheKey = md5(round($lat, 4) . ',' . round($lng, 4));
$cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $cacheKey . '.json';

if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < 86400 * 7)) {
    $cached = @file_get_contents($cacheFile);
    if ($cached) {
        echo $cached;
        exit;
    }
}

// 4. Build headers using config.local.php constants (no invented domains)
$email = defined('NOMINATIM_EMAIL') && NOMINATIM_EMAIL !== '' ? NOMINATIM_EMAIL : null;
$referer = defined('NOMINATIM_REFERER') && NOMINATIM_REFERER !== '' ? NOMINATIM_REFERER : null;

$userAgent = $email ? "FixItPro-Bacolod/1.0 ({$email})" : "FixItPro-Bacolod/1.0";

$headerLines = [
    "User-Agent: {$userAgent}",
    "Accept-Language: en-PH,en;q=0.9",
];
if ($referer) {
    $headerLines[] = "Referer: {$referer}";
}

$url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=' . urlencode((string)$lat) . '&lon=' . urlencode((string)$lng) . '&addressdetails=1';

$context = stream_context_create([
    'http' => [
        'method'        => 'GET',
        'header'        => implode("\r\n", $headerLines) . "\r\n",
        'timeout'       => 4,
        'ignore_errors' => true,
    ]
]);

$response = @file_get_contents($url, false, $context);

if (!$response) {
    echo json_encode(['success' => false, 'address' => null]);
    exit;
}

$data = json_decode($response, true);
if (!is_array($data) || empty($data['address'])) {
    echo json_encode(['success' => false, 'address' => null]);
    exit;
}

$payload = json_encode([
    'success' => true,
    'address' => $data['address'],
    'display_name' => $data['display_name'] ?? '',
]);

@file_put_contents($cacheFile, $payload);

echo $payload;
