<?php
/** Shared arrival evidence rules; authorization and row locks belong to BookingService. */
final class ArrivalPolicy {
    public static function specificQuoteRadiusMeters(): float {
        $configured = getenv('FIXITPRO_SPECIFIC_ARRIVAL_RADIUS_METERS');
        if ($configured === false || $configured === '') return 30.0;
        if (!is_numeric($configured) || !is_finite((float)$configured) || (float)$configured <= 0) {
            throw new RuntimeException('Invalid specific-service arrival radius configuration.');
        }
        return (float)$configured;
    }

    public static function gpsEvidence(array $booking, ?array $fix, int $nowMs, ?float $radiusMeters = null): array {
        if (empty($booking['destination_confirmed']) || !self::coordinates($booking['lat'] ?? null, $booking['lng'] ?? null)) {
            throw new DomainException('The exact service destination is unconfirmed. Request manual arrival confirmation.');
        }
        if (!$fix || (int)($fix['booking_id'] ?? 0) !== (int)$booking['id'] || (int)$fix['worker_id'] !== (int)$booking['worker_id']) {
            throw new DomainException('No GPS update for this travel session. Enable location access and retry, or request manual confirmation.');
        }
        if (!self::coordinates($fix['lat'] ?? null, $fix['lng'] ?? null)) {
            throw new DomainException('GPS coordinates are invalid. Retry or request manual confirmation.');
        }
        $timestamp = (int)($fix['fix_timestamp_ms'] ?? 0);
        // MariaDB converts its TIMESTAMP to epoch seconds; no session timezone guess.
        $receivedMs = is_numeric($fix['received_at_seconds'] ?? null) ? (int)$fix['received_at_seconds'] * 1000 : null;
        if ($timestamp < (int)$booking['travel_started_at_ms'] || $timestamp > $nowMs || $nowMs - $timestamp > 60000
            || $receivedMs === null || $receivedMs > $nowMs || $nowMs - $receivedMs > 60000) {
            throw new DomainException('GPS evidence is stale or predates travel. Wait for a fresh update or request manual confirmation.');
        }
        $accuracy = $fix['accuracy_m'] ?? null;
        if (!is_numeric($accuracy) || !is_finite((float)$accuracy) || (float)$accuracy <= 0 || (float)$accuracy > MAX_ARRIVAL_ACCURACY_METERS) {
            throw new DomainException('GPS accuracy is insufficient. Retry outdoors or request manual confirmation.');
        }
        $distance = self::distance((float)$booking['lat'], (float)$booking['lng'], (float)$fix['lat'], (float)$fix['lng']);
        if ($distance > ($radiusMeters ?? SHARED_GEOFENCE_RADIUS_METERS)) {
            throw new DomainException('GPS has not verified arrival at the service destination. Move closer and retry, or request manual confirmation.');
        }
        return ['lat'=>(float)$fix['lat'], 'lng'=>(float)$fix['lng'], 'accuracy'=>(float)$accuracy, 'distance'=>$distance];
    }

    public static function coordinates($lat, $lng): bool {
        return is_numeric($lat) && is_numeric($lng) && is_finite((float)$lat) && is_finite((float)$lng)
            && (float)$lat >= -90 && (float)$lat <= 90 && (float)$lng >= -180 && (float)$lng <= 180;
    }

    public static function distance(float $lat, float $lng, float $otherLat, float $otherLng): float {
        $a = sin(deg2rad($otherLat - $lat) / 2) ** 2
            + cos(deg2rad($lat)) * cos(deg2rad($otherLat)) * sin(deg2rad($otherLng - $lng) / 2) ** 2;
        return 6371000 * 2 * asin(sqrt(max(0, min(1, $a))));
    }

    public static function canRequestRecovery(PDO $pdo, array $booking): bool {
        return $booking['status'] === 'arrived' && empty($booking['proposed_time'])
            && !self::confirmed($pdo, $booking);
    }

    public static function confirmed(PDO $pdo, array $booking): bool {
        if (empty($booking['arrival_verified_at']) || !empty($booking['proposed_time'])) return false;
        $hasTravel = !empty($booking['travel_started_at']) && !empty($booking['travel_started_at_ms']);
        if (($booking['arrival_method'] ?? '') === 'gps') {
            return $hasTravel && !empty($booking['destination_confirmed']) && self::coordinates($booking['lat'], $booking['lng'])
                && self::coordinates($booking['arrival_lat'], $booking['arrival_lng'])
                && is_numeric($booking['arrival_accuracy_m']) && (float)$booking['arrival_accuracy_m'] > 0
                && (float)$booking['arrival_accuracy_m'] <= MAX_ARRIVAL_ACCURACY_METERS
                && self::distance((float)$booking['lat'], (float)$booking['lng'], (float)$booking['arrival_lat'], (float)$booking['arrival_lng']) <= SHARED_GEOFENCE_RADIUS_METERS;
        }
        if (($booking['arrival_method'] ?? '') !== 'manual') return false;
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM booking_arrival_requests WHERE booking_id=? AND worker_id=? AND status='approved' AND requested_at>=? AND resolved_at>=requested_at AND resolved_by<>worker_id AND ((resolved_actor_role='customer' AND resolved_by=?) OR (?=1 AND resolved_actor_role='admin' AND CHAR_LENGTH(TRIM(independent_evidence))>=10 AND CHAR_LENGTH(TRIM(resolution_reason))>=10))");
        $stmt->execute([(int)$booking['id'], (int)$booking['worker_id'], substr($hasTravel ? $booking['travel_started_at'] : $booking['created_at'], 0, 19), (int)$booking['customer_id'], (int)$hasTravel]);
        return (int)$stmt->fetchColumn() > 0;
    }
}
