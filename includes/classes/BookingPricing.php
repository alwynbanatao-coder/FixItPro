<?php
require_once __DIR__ . '/../numeric_validation.php';

final class BookingPricing {
    public static function estimatedDuration(mixed $value): int {
        return validatedInteger($value, 'Estimated duration', 1, 8);
    }

    public static function minimumDuration(mixed $value): float {
        $hours = validatedDecimal($value, 'Minimum billable duration', 1, 8);
        if (abs($hours * 2 - round($hours * 2)) > 0.000001) {
            throw new InvalidArgumentException('Minimum billable duration must use half-hour increments.');
        }
        return $hours;
    }

    public static function laborCost(mixed $rate, float $hours, float $minimum): float {
        $rate = validatedDecimal($rate, 'Hourly rate', 0, 99999999.99);
        $cents = (int)round($rate * 100);
        $amountCents = (int)round($cents * max($hours, $minimum), 0, PHP_ROUND_HALF_UP);
        if ($amountCents > 9999999999) {
            throw new InvalidArgumentException('Labor amount exceeds the supported monetary limit.');
        }
        return $amountCents / 100;
    }

    public static function reservationHours(array $booking): float {
        return isset($booking['estimated_duration_hours'])
            ? (float)$booking['estimated_duration_hours']
            : (defined('BOOKING_ESTIMATED_DURATION_MINUTES') ? BOOKING_ESTIMATED_DURATION_MINUTES / 60 : 2.0);
    }

    public static function hasSnapshot(array $booking): bool {
        return ($booking['pricing_method'] ?? null) === 'hourly'
            && isset($booking['hourly_rate_snapshot'], $booking['minimum_billable_hours_snapshot'], $booking['estimated_duration_hours']);
    }

    public static function finalBilling(array $booking, int $elapsedSeconds): array {
        if ($elapsedSeconds < 0) throw new InvalidArgumentException('Invalid elapsed working time.');
        $actual = $elapsedSeconds / 3600;
        $review = !self::hasSnapshot($booking)
            || $actual > (defined('OVERTIME_REVIEW_THRESHOLD_HOURS') ? OVERTIME_REVIEW_THRESHOLD_HOURS : 12);
        if ($review) return ['actual_hours'=>$actual, 'billable_hours'=>null, 'price'=>null, 'review'=>1];
        $cap = defined('MAX_BILLABLE_HOURS_PER_JOB') ? MAX_BILLABLE_HOURS_PER_JOB : 8.0;
        $hours = min($cap, max((float)$booking['minimum_billable_hours_snapshot'], ceil($actual * 2) / 2));
        try {
            $price = self::laborCost($booking['hourly_rate_snapshot'], $hours, (float)$booking['minimum_billable_hours_snapshot']);
        } catch (InvalidArgumentException $exception) {
            // Completion must not overflow DECIMAL or silently truncate money.
            return ['actual_hours'=>$actual, 'billable_hours'=>null, 'price'=>null, 'review'=>1];
        }
        return ['actual_hours'=>$actual, 'billable_hours'=>$hours, 'price'=>$price, 'review'=>0];
    }
}
