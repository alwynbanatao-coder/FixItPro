<?php
/** Bacolod service eligibility. Coordinates are WGS84; polygon output is Leaflet [lat,lng]. */
function serviceCoordinatesValid($lat, $lng): bool {
    foreach ([$lat, $lng] as $value) {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value) || !is_finite((float)$value)) return false;
    }
    return abs((float)$lat) <= 90 && abs((float)$lng) <= 180;
}

function getBacolodBoundaryPolygon(): array {
    static $polygon = null;
    if ($polygon !== null) return $polygon;
    $polygon = [];
    $data = json_decode((string)@file_get_contents(__DIR__.'/../assets/data/bacolod-boundary.geojson'), true);
    $geometry = $data['features'][0]['geometry'] ?? [];
    // The pinned source contains one closed outer ring. Refuse an unreviewed topology change.
    if (!is_array($geometry) || ($geometry['type'] ?? '') !== 'Polygon'
        || !is_array($geometry['coordinates'] ?? null) || count($geometry['coordinates']) !== 1) return [];
    $ring = $geometry['coordinates'][0];
    if (!is_array($ring) || count($ring) < 4 || $ring[0] !== $ring[count($ring)-1]) return [];
    foreach ($ring as $point) {
        if (!is_array($point) || count($point) !== 2 || !serviceCoordinatesValid($point[1], $point[0])) return [];
    }
    return $polygon = array_map(static fn($p) => [(float)$p[1], (float)$p[0]], $ring);
}

function isWithinBacolodBoundary($lat, $lng): bool {
    if (!serviceCoordinatesValid($lat, $lng)) return false;
    $lat = (float)$lat; $lng = (float)$lng;
    $polygon = getBacolodBoundaryPolygon();
    $inside = false;
    for ($i = 1, $count = count($polygon); $i < $count; $i++) {
        [$ay, $ax] = $polygon[$i-1]; [$by, $bx] = $polygon[$i];
        $dx = $bx-$ax; $dy = $by-$ay;
        // Include the mapped edge, with only floating-point roundoff tolerance (~0.01mm).
        $length = hypot($dx, $dy);
        if ($length > 0 && abs($dx*($lat-$ay)-$dy*($lng-$ax)) <= 1e-10*$length
            && $lng >= min($ax,$bx)-1e-10 && $lng <= max($ax,$bx)+1e-10
            && $lat >= min($ay,$by)-1e-10 && $lat <= max($ay,$by)+1e-10) return true;
        if (($ay > $lat) !== ($by > $lat) && $lng < ($bx-$ax)*($lat-$ay)/($by-$ay)+$ax) $inside = !$inside;
    }
    return $inside;
}

/** Address-only bookings remain unconfirmed; never substitute an invented GPS pin. */
function isDeclaredBacolodAddress(string $address): bool {
    $parts = array_map('trim', explode(',', $address));
    if (count($parts) < 3 || array_pop($parts) !== 'Bacolod City') return false;
    $barangay = array_pop($parts);
    return array_key_exists($barangay, getBacolodBarangayCoordinates()) && trim(implode(' ', $parts)) !== '';
}
