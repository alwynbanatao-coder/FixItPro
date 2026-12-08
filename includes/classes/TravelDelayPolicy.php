<?php
declare(strict_types=1);

/** Approved, configurable specific-quote travel timing rules. */
final class TravelDelayPolicy {
    private static function minutes(string $name, int $default): int {
        $value = getenv($name);
        if ($value === false || $value === '') return $default;
        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parsed === false) throw new RuntimeException('Invalid travel delay policy configuration: ' . $name);
        return $parsed;
    }

    public static function readinessRenewalMinutes(): int {
        return self::minutes('FIXITPRO_TRAVEL_READINESS_RENEWAL_MINUTES', 15);
    }

    public static function delayNotificationMinutes(): int {
        return self::minutes('FIXITPRO_TRAVEL_DELAY_NOTIFICATION_MINUTES', 15);
    }

    public static function customerRemedyMinutes(): int {
        return self::minutes('FIXITPRO_TRAVEL_CUSTOMER_REMEDY_MINUTES', 30);
    }

    public static function readinessExpired(array $auth, int $nowSeconds): bool {
        return ($auth['status'] ?? '') === 'confirmed'
            && !empty($auth['confirmed_at'])
            && $nowSeconds >= strtotime((string)$auth['confirmed_at']) + self::readinessRenewalMinutes() * 60;
    }

    public static function originalArrivalSeconds(array $auth): ?int {
        if (empty($auth['departed_at']) || (int)($auth['estimated_travel_minutes'] ?? 0) < 1) return null;
        return strtotime((string)$auth['departed_at']) + (int)$auth['estimated_travel_minutes'] * 60;
    }

    public static function remedyAvailable(array $auth, int $nowSeconds): bool {
        if (!empty($auth['worker_arrival_confirmed_at']) || !empty($auth['arrival_verified_at'])) return false;
        $original = self::originalArrivalSeconds($auth);
        return $original !== null && $nowSeconds >= $original + self::customerRemedyMinutes() * 60;
    }
}
