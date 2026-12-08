<?php
// Discovery intent contains IDs only, never address text or booking authority.
function clearBookingIntent(array &$session): void {
    unset($session['pending_booking']);
    $target = $session['redirect_after_login'] ?? null;
    if (is_string($target) && preg_match('~/customer/(?:book|discover)\.php$~D', (string)parse_url($target, PHP_URL_PATH))) {
        unset($session['redirect_after_login']);
    }
}

function bookingIntentId(mixed $value): ?int {
    return is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value)
        && (float)$value <= 2147483647 ? (int)$value : null;
}

function bookingIntentServices(mixed $value): array {
    $raw = is_string($value) ? explode(',', $value) : (is_array($value) ? $value : []);
    $ids = [];
    foreach ($raw as $item) {
        $id = bookingIntentId(is_int($item) ? (string)$item : $item);
        if ($id !== null) {
            $ids[$id] = $id;
            if (count($ids) >= 50) {
                break;
            }
        }
    }
    $list = array_values($ids);
    sort($list);
    return $list;
}

function rememberBookingIntent(array &$session, array $query, ?int $now = null): array {
    clearBookingIntent($session);
    $intent = [
        'worker_id'=>bookingIntentId($query['worker_id'] ?? null),
        'category_id'=>bookingIntentId($query['category'] ?? ($query['category_id'] ?? null)),
        'created_at'=>$now ?? time(),
    ];
    $services = bookingIntentServices($query['services'] ?? null);
    if ($services) {
        $intent['services'] = $services;
    }
    return $session['pending_booking'] = $intent;
}

function currentBookingIntent(array &$session, ?int $now = null): ?array {
    $intent = $session['pending_booking'] ?? null;
    if ($intent === null) return null;
    $now = $now ?? time();
    if (!is_array($intent) || !is_int($intent['created_at'] ?? null)
        || $intent['created_at'] > $now || $now - $intent['created_at'] >= 1800) {
        clearBookingIntent($session); return null;
    }
    foreach (['worker_id','category_id'] as $key) {
        if (!array_key_exists($key,$intent) || ($intent[$key] !== null
            && (!is_int($intent[$key]) || $intent[$key] < 1 || $intent[$key] > 2147483647))) {
            clearBookingIntent($session); return null;
        }
    }
    $clean = array_intersect_key($intent, array_flip(['worker_id','category_id','created_at']));
    if (array_key_exists('services', $intent)) {
        $services = bookingIntentServices($intent['services']);
        if (!$services) {
            clearBookingIntent($session); return null;
        }
        $clean['services'] = $services;
    }
    // Drop legacy/private extras rather than carrying arbitrary request fields.
    return $session['pending_booking'] = $clean;
}

function bookingIntentTarget(array $intent, string $baseUrl, bool $useDiscover = false): string {
    $params = [
        'worker_id' => $intent['worker_id'] ?? null,
        'category' => $intent['category_id'] ?? null,
        'services' => !empty($intent['services']) ? implode(',', $intent['services']) : null,
    ];
    $query = http_build_query(array_filter($params, static fn($value) => $value !== null && $value !== ''));
    return $baseUrl . '/customer/' . ($useDiscover ? 'discover.php' : 'book.php') . ($query !== '' ? '?' . $query : '');
}

// Called at successful sign-in as well as dashboard navigation, so OAuth's
// existing direct-return path cannot reuse an expired customer search target.
function prepareBookingIntentForRole(array &$session, string $role): void {
    if ($role === 'customer') currentBookingIntent($session);
    else clearBookingIntent($session);
}
