<?php
require_once __DIR__ . '/TravelEligibility.php';

/** Lifecycle occupancy is broader than customer GPS sharing (which ends at arrival). */
final class ActiveJobPolicy {
    private static function completionSchemaReady(PDO $pdo): bool {
        static $ready;
        $ready ??= new WeakMap();
        if (isset($ready[$pdo])) {
            return true;
        }
        $exists = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            && (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_travel_authorizations' AND COLUMN_NAME='completion_verified_at'")->fetchColumn() === 1;
        if ($exists) {
            $ready[$pdo] = true;
        }
        return $exists;
    }

    public static function sql(string $alias = 'b', ?PDO $pdo = null): string {
        if (!preg_match('/^[a-z_]+$/D', $alias)) throw new InvalidArgumentException('Invalid internal alias.');
        $inProgressClause = "$alias.status='in_progress'";
        if ($pdo !== null && self::completionSchemaReady($pdo)) {
            $inProgressClause = "($alias.status='in_progress' AND NOT ($alias.booking_model='specific_quote' AND EXISTS (SELECT 1 FROM booking_travel_authorizations bta_active WHERE bta_active.booking_id=$alias.id AND bta_active.status='departed' AND bta_active.completion_status IN ('submitted','disputed'))))";
        }
        return "($alias.status='arrived' OR {$inProgressClause} OR ($alias.status='accepted' AND ($alias.travel_started_at IS NOT NULL OR $alias.travel_started_at_ms IS NOT NULL)))";
    }

    public static function sessions(PDO $pdo, int $workerId, bool $forUpdate = false): array {
        $q = $pdo->prepare('SELECT b.id,b.worker_id,b.status,b.travel_started_at,b.travel_started_at_ms,b.proposed_time FROM bookings b WHERE b.worker_id=? AND ' . self::sql('b', $pdo) . ' ORDER BY b.id' . ($forUpdate ? ' FOR UPDATE' : ''));
        $q->execute([$workerId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function assertNoOther(PDO $pdo, int $workerId, int $bookingId): void {
        // Caller holds worker_profiles first. This is a current locking read, not a stale MVCC snapshot.
        foreach (self::sessions($pdo, $workerId, true) as $session) {
            if ((int)$session['id'] !== $bookingId) throw new DomainException('Another job is already active. Complete or resolve that job before starting travel or work on this booking. This booking remains unchanged.');
        }
    }

    public static function travelEligibility(PDO $pdo, array $booking, ?int $now = null): array {
        $result = TravelEligibility::evaluate($booking, $now);
        if (!$result['can_start']) return $result;
        if (($booking['travel_started_at_ms'] ?? null) !== null) return ['can_start'=>false,'reason'=>'A travel session is already recorded. Its incomplete state needs review before another travel start.'];
        foreach (self::sessions($pdo, (int)$booking['worker_id']) as $session) {
            if ((int)$session['id'] !== (int)$booking['id']) return ['can_start'=>false,'reason'=>'Another job is already active. Complete or resolve it before starting this booking.'];
        }
        return $result;
    }

    public static function canTrack(array $booking, array $sessions): bool {
        return $booking['status'] === 'accepted' && !empty($booking['travel_started_at']) && !empty($booking['travel_started_at_ms'])
            && empty($booking['proposed_time']) && count($sessions) === 1 && (int)$sessions[0]['id'] === (int)$booking['id'];
    }
}
