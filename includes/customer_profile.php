<?php
/** Customer saved-address profile helpers. The profile address is private account data. */
require_once __DIR__ . '/service_area.php';

function customerProfileBarangays(): array
{
    return [
        'Alangilan', 'Alijis', 'Banago', 'Bata', 'Cabug', 'Estefania', 'Felisa', 'Granada',
        'Handumanan', 'Mandalagan', 'Mansilingan', 'Montevista', 'Pahanocoy', 'Punta Taytay',
        'Singcang-Airport', 'Sum-ag', 'Taculing', 'Tangub', 'Villamonte', 'Vista Alegre',
        'Barangay 1', 'Barangay 2', 'Barangay 3', 'Barangay 4', 'Barangay 5', 'Barangay 6',
        'Barangay 7', 'Barangay 8', 'Barangay 9', 'Barangay 10', 'Barangay 11', 'Barangay 12',
        'Barangay 13', 'Barangay 14', 'Barangay 15', 'Barangay 16', 'Barangay 17', 'Barangay 18',
        'Barangay 19', 'Barangay 20', 'Barangay 21', 'Barangay 22', 'Barangay 23', 'Barangay 24',
        'Barangay 25', 'Barangay 26', 'Barangay 27', 'Barangay 28', 'Barangay 29', 'Barangay 30',
        'Barangay 31', 'Barangay 32', 'Barangay 33', 'Barangay 34', 'Barangay 35', 'Barangay 36',
        'Barangay 37', 'Barangay 38', 'Barangay 39', 'Barangay 40', 'Barangay 41',
    ];
}

/** Keep the optional unit in the existing column without changing legacy addresses. */
function customerProfileAddressParts(array $profile): array
{
    $stored = (string)($profile['default_landmark'] ?? '');
    return [
        'house' => str_starts_with($stored, 'unit:') ? substr($stored, 5) : '',
        'street' => (string)($profile['address'] ?? ''),
        'legacy_landmark' => str_starts_with($stored, 'unit:') ? '' : $stored,
    ];
}

/** A matching house number and street are required for address-level evidence. */
function customerAddressPinAssessment(?array $result, float $lat, float $lng, string $house = '', string $street = ''): array
{
    if (!is_array($result) || !serviceCoordinatesValid($result['lat'] ?? null, $result['lon'] ?? null)) {
        return ['status' => 'unavailable', 'distance_m' => null];
    }
    $address = is_array($result['address'] ?? null) ? $result['address'] : [];
    $precise = trim((string)($address['house_number'] ?? '')) !== '';
    if ($precise && $house !== '') {
        $number = trim((string)$address['house_number']);
        $precise = preg_match('/(?<![0-9])' . preg_quote($number, '/') . '(?![0-9])/iu', $house) === 1;
    } elseif ($house === '' && $street !== '') {
        $precise = false;
    }
    if ($precise && $street !== '') {
        $road = trim((string)($address['road'] ?? ''));
        $normalize = static fn(string $text): string => preg_replace('/[^a-z0-9]/', '', mb_strtolower($text));
        $entered = $normalize($street);
        $returned = $normalize($road);
        $precise = $returned !== '' && ($entered === $returned || str_contains($entered, $returned) || str_contains($returned, $entered));
    }
    if (!$precise) return ['status' => 'approximate', 'distance_m' => null];
    $latDelta = deg2rad((float)$result['lat'] - $lat);
    $lngDelta = deg2rad((float)$result['lon'] - $lng);
    $a = sin($latDelta / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad((float)$result['lat'])) * sin($lngDelta / 2) ** 2;
    $distance = 6371000 * 2 * atan2(sqrt($a), sqrt(max(0, 1 - $a)));
    return ['status' => $distance <= 50 ? 'matched' : 'mismatch', 'distance_m' => round($distance, 1)];
}

function customerProfileAddressSchemaReady(PDO $pdo): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $columns = $pdo->query("PRAGMA table_info('users')")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($columns, 'name');
        return count(array_intersect(['default_barangay', 'default_landmark', 'default_lat', 'default_lng'], $names)) === 4;
    }
    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
          AND COLUMN_NAME IN ('default_barangay','default_landmark','default_lat','default_lng')");
    $stmt->execute();
    return (int)$stmt->fetchColumn() === 4;
}

function customerProfileAddressIsComplete(array $profile): bool
{
    $barangays = customerProfileBarangays();
    return trim((string)($profile['name'] ?? '')) !== ''
        && trim((string)($profile['email'] ?? '')) !== ''
        && trim((string)($profile['phone'] ?? '')) !== ''
        && trim((string)($profile['address'] ?? '')) !== ''
        && in_array((string)($profile['default_barangay'] ?? ''), $barangays, true)
        && serviceCoordinatesValid($profile['default_lat'] ?? null, $profile['default_lng'] ?? null)
        && isWithinBacolodBoundary($profile['default_lat'], $profile['default_lng']);
}

function customerProfileAddressInputError(array $input): ?string
{
    foreach (['address', 'default_barangay', 'default_landmark', 'default_house', 'default_lat', 'default_lng', 'address_confirmed'] as $field) {
        if (isset($input[$field]) && !is_string($input[$field]) && !is_numeric($input[$field])) {
            return 'The submitted address contains an invalid field. Review it and try again.';
        }
    }
    $street = trim((string)($input['address'] ?? ''));
    $barangay = trim((string)($input['default_barangay'] ?? ''));
    $house = trim((string)($input['default_house'] ?? ''));
    $lat = $input['default_lat'] ?? '';
    $lng = $input['default_lng'] ?? '';

    if ($street === '' || mb_strlen($street) > 500) return 'Enter a street, purok, sitio, or subdivision (up to 500 characters).';
    if (($qualityError = validateBookingAddressQuality($street)) !== null) return $qualityError;
    if (!in_array($barangay, customerProfileBarangays(), true)) return 'Choose a valid Bacolod City barangay.';
    if (mb_strlen($house) > 250) return 'Keep the house, block, lot, or unit within 250 characters.';
    if (!serviceCoordinatesValid($lat, $lng)) return 'Confirm the default location by placing a pin on the map.';
    if (!isWithinBacolodBoundary((float)$lat, (float)$lng)) return 'The saved address pin must be within Bacolod City.';
    if (($input['address_confirmed'] ?? '') !== '1') return 'Confirm that the address and pin identify the service destination.';
    return null;
}

function loadCustomerProfileAddress(PDO $pdo, int $userId): array
{
    if (!customerProfileAddressSchemaReady($pdo)) return ['storage_ready' => false];
    $stmt = $pdo->prepare("SELECT id, name, email, phone, address, default_barangay, default_landmark,
            default_lat, default_lng FROM users WHERE id = ? AND role = 'customer' LIMIT 1");
    $stmt->execute([$userId]);
    $profile = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $profile['storage_ready'] = true;
    $profile['complete'] = customerProfileAddressIsComplete($profile);
    return $profile;
}

function assertCustomerProfileAddressComplete(PDO $pdo, int $userId): void
{
    if (!customerProfileAddressSchemaReady($pdo)) {
        throw new DomainException('Customer address setup cannot be verified because required address columns are unavailable. Booking creation is disabled until the approved database update is installed.', 503);
    }
    $profile = loadCustomerProfileAddress($pdo, $userId);
    if (empty($profile['id']) || empty($profile['complete'])) {
        throw new DomainException('Complete your My Profile address, Bacolod barangay, and confirmed map pin before submitting a booking.');
    }
}
