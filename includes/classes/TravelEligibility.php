<?php
final class TravelEligibility {
    public static function evaluate(array $booking, ?int $now = null): array {
        $result = static fn(string $reason): array => ['can_start'=>false,'reason'=>$reason];
        if (($booking['status'] ?? '') !== 'accepted') return $result('Travel requires an accepted booking.');
        if (!empty($booking['travel_started_at'])) return $result('Travel has already started. Continue the existing session.');
        if (!empty($booking['proposed_time'])) return $result('Travel is unavailable while a reschedule proposal is unresolved.');
        $zone = new DateTimeZone('Asia/Manila');
        $raw = $booking['scheduled_at'] ?? '';
        $scheduled = is_string($raw) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $zone) : false;
        if (!$scheduled || $scheduled->format('Y-m-d H:i:s') !== $raw) return $result('The booking schedule needs review.');
        $today = (new DateTimeImmutable('@'.($now ?? time())))->setTimezone($zone)->format('Y-m-d');
        $date = $scheduled->format('Y-m-d');
        if ($date > $today) return $result('Travel will be available on your scheduled work date. Scheduled: '.$scheduled->format('M d, Y').' (Asia/Manila).');
        if ($date < $today) return $result('The scheduled work date has passed. This booking needs review or rescheduling before travel.');
        return ['can_start'=>true,'reason'=>'Travel is available today (Asia/Manila).'];
    }
}
