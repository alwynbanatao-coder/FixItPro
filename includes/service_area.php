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

/** Sourced land-only map overlay; never substitutes for booking validation. */
function getBacolodLandDisplay(): array {
    static $data = null;
    if ($data === null) {
        $data = json_decode((string)@file_get_contents(__DIR__.'/../assets/data/bacolod-land.geojson'), true);
    }
    return is_array($data) ? $data : ['type'=>'FeatureCollection', 'features'=>[]];
}

/** Address-only bookings remain unconfirmed; never substitute an invented GPS pin. */
function isDeclaredBacolodAddress(string $address): bool {
    $parts = array_map('trim', explode(',', $address));
    if (count($parts) < 3 || array_pop($parts) !== 'Bacolod City') return false;
    $barangay = array_pop($parts);
    return array_key_exists($barangay, getBacolodBarangayCoordinates()) && trim(implode(' ', $parts)) !== '';
}

/** Calculate great-circle distance between two coordinates in kilometers using Haversine formula. */
function bacolodDistanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
         sin($dLng / 2) * sin($dLng / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadiusKm * $c;
}

/**
 * Validates booking street address and optional/mandatory landmark quality.
 * Returns null if valid, or a descriptive validation error string if invalid.
 */
function validateBookingAddressQuality(?string $street, ?string $landmark = null): ?string {
    $street = trim((string)$street);
    if ($street === '') {
        return 'Enter your street, building, or purok address.';
    }
    if (mb_strlen($street) < 8) {
        return 'Enter a more specific street address (at least 8 characters, e.g., house number and street or subdivision).';
    }
    $words = preg_split('/\s+/u', $street, -1, PREG_SPLIT_NO_EMPTY);
    if (count($words) < 2) {
        return 'Enter a complete street address including street name and house/purok number.';
    }
    if (preg_match('/(.)\1{4,}/u', $street)) {
        return 'Enter a valid street address.';
    }
    $placeholders = ['test', 'asdf', 'none', 'n/a', 'na', 'fake', 'unknown', 'sample', 'xxx', 'qwerty', 'nowhere', 'null', 'nothing', 'whatever'];
    $cleanStreet = strtolower(trim(preg_replace('/[^a-z0-9]/i', '', $street)));
    if (in_array($cleanStreet, $placeholders, true)) {
        return 'Enter a valid street address instead of a placeholder.';
    }

    if ($landmark !== null) {
        $landmark = trim((string)$landmark);
        if ($landmark === '') {
            return 'Enter a nearby landmark or reference point (at least 5 characters) to help the worker locate you.';
        }
        if (mb_strlen($landmark) < 5) {
            return 'Enter a nearby landmark or reference point of at least 5 characters.';
        }
        if (preg_match('/(.)\1{4,}/u', $landmark)) {
            return 'Enter a recognizable landmark or reference point.';
        }
        $cleanLandmark = strtolower(trim(preg_replace('/[^a-z0-9]/i', '', $landmark)));
        if (in_array($cleanLandmark, $placeholders, true)) {
            return 'Enter a recognizable landmark or reference point instead of a placeholder.';
        }
    }

    return null;
}

/**
 * Enforces geographic consistency between a selected Bacolod barangay and the customer's map pin.
 *
 * @throws InvalidArgumentException
 */
function assertAddressBarangayPinConsistency(string $barangay, ?float $lat, ?float $lng): void {
    if ($lat === null || $lng === null || !serviceCoordinatesValid($lat, $lng)) {
        throw new InvalidArgumentException('A confirmed map pin within Bacolod City is required.');
    }
    $centroids = function_exists('getBacolodBarangayCoordinates') ? getBacolodBarangayCoordinates() : [];
    if (!isset($centroids[$barangay])) {
        throw new InvalidArgumentException('Select a valid Bacolod City barangay.');
    }
    [$cLat, $cLng] = $centroids[$barangay];
    $distanceKm = bacolodDistanceKm((float)$lat, (float)$lng, (float)$cLat, (float)$cLng);
    $isExpansive = in_array($barangay, [
        'Alangilan', 'Granada', 'Cabug', 'Felisa', 'Handumanan',
        'Mansilingan', 'Punta Taytay', 'Vista Alegre', 'Sum-ag', 'Pahanocoy', 'Tangub'
    ], true);
    $maxAllowedRadiusKm = $isExpansive ? 6.5 : 3.5;
    if ($distanceKm > $maxAllowedRadiusKm) {
        $roundedDist = round($distanceKm, 1);
        throw new InvalidArgumentException("The pinned location is {$roundedDist} km away from {$barangay}'s center. Please place your pin within {$barangay} or select the matching barangay.");
    }
}
