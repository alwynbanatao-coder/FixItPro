<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/PrivateReverseGeocoder.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
requireLogin(ROLE_CUSTOMER);

function reverseGeocodeRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    reverseGeocodeRespond(405, [
        'success' => false,
        'error' => 'method_not_allowed',
        'message' => 'Use the address lookup form to check a map pin.',
    ]);
}
if ($method === 'POST' && !isValidCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    reverseGeocodeRespond(403, [
        'success' => false,
        'error' => 'invalid_csrf',
        'message' => 'Refresh the page and try selecting the pin again.',
    ]);
}

$input = $method === 'POST' ? $_POST : $_GET;
$lat = filter_var($input['lat'] ?? null, FILTER_VALIDATE_FLOAT);
$lng = filter_var($input['lng'] ?? null, FILTER_VALIDATE_FLOAT);
if ($lat === false || $lng === false || $lat === null || $lng === null) {
    reverseGeocodeRespond(400, [
        'success' => false,
        'error' => 'invalid_coordinates',
        'message' => 'Choose a valid map location inside Bacolod City.',
    ]);
}

if (!isWithinBacolodBoundary((float)$lat, (float)$lng)) {
    reverseGeocodeRespond(422, [
        'success' => false,
        'error' => 'outside_service_area',
        'message' => 'The selected pin is outside Bacolod City.',
    ]);
}

$privateEndpoint = is_string(PRIVATE_REVERSE_GEOCODER_URL) ? trim(PRIVATE_REVERSE_GEOCODER_URL) : '';
if ($privateEndpoint === '') {
    reverseGeocodeRespond(503, [
        'success' => false,
        'error' => 'reverse_geocoder_disabled',
        'message' => 'The pin is inside Bacolod City, but private automatic address lookup is not configured. Enter the address manually.',
    ]);
}

$now = microtime(true);
$lastRequest = (float)($_SESSION['last_geocode_time'] ?? 0.0);
if (($now - $lastRequest) < 1.0) {
    reverseGeocodeRespond(429, [
        'success' => false,
        'error' => 'rate_limited',
        'message' => 'Please wait a moment before looking up another map pin.',
    ]);
}
$_SESSION['last_geocode_time'] = $now;

try {
    $geocoder = new PrivateReverseGeocoder($privateEndpoint);
    reverseGeocodeRespond(200, $geocoder->lookup((float)$lat, (float)$lng));
} catch (PrivateReverseGeocoderException $exception) {
    reverseGeocodeRespond($exception->httpStatus, [
        'success' => false,
        'error' => $exception->errorCode,
        'message' => $exception->getMessage(),
    ]);
}
