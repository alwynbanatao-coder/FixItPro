<?php
declare(strict_types=1);

require_once __DIR__ . '/WorkerCategoryEligibilityService.php';

final class ScopeReviewService {
    public static function screen(PDO $pdo, int $categoryId, string $description): array {
        return (new WorkerCategoryEligibilityService($pdo))->screenJobDescriptionScope($categoryId, $description);
    }

    public static function assertAllowed(array $screen): void {
        if (!empty($screen['is_prohibited'])) {
            throw new DomainException(
                "This request includes work outside FixItPro's permitted residential service scope. Remove the prohibited work or contact an appropriately licensed professional.",
                422
            );
        }
    }

    public static function flagAmbiguousBooking(
        PDO $pdo,
        int $bookingId,
        array $screen,
        int $actorId,
        string $actorRole
    ): void {
        if (empty($screen['is_ambiguous']) || !empty($screen['is_prohibited'])) return;
        if (!in_array($actorRole, ['customer', 'worker', 'admin', 'system'], true)) {
            throw new InvalidArgumentException('Invalid scope-review actor.');
        }
        if (!self::reviewColumnReady($pdo)) {
            throw new DomainException('Job-scope review is unavailable until the required database update is installed.', 503);
        }

        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $bookingQuery = $pdo->prepare(
            'SELECT status FROM bookings WHERE id=?' . ($driver === 'sqlite' ? '' : ' FOR UPDATE')
        );
        $bookingQuery->execute([$bookingId]);
        $status = $bookingQuery->fetchColumn();
        if ($status === false) throw new DomainException('Booking not found.', 404);

        $pdo->prepare('UPDATE bookings SET requires_admin_review=1 WHERE id=?')->execute([$bookingId]);
        $reason = 'Scope review required: ambiguous work terms ' . implode(', ', $screen['flagged_terms'] ?? []);
        $historyCheck = $pdo->prepare('SELECT 1 FROM booking_status_history WHERE booking_id=? AND reason LIKE ? LIMIT 1');
        $historyCheck->execute([$bookingId, 'Scope review required:%']);
        if (!$historyCheck->fetchColumn()) {
            $history = $pdo->prepare('
                INSERT INTO booking_status_history(booking_id,from_status,to_status,changed_by,actor_role,reason)
                VALUES(?,?,?,?,?,?)
            ');
            $history->execute([$bookingId, $status, $status, $actorId > 0 ? $actorId : null, $actorRole, $reason]);
        }

        $admins = $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        $notice = $pdo->prepare("
            INSERT INTO notifications(user_id,title,message,type,dedupe_key)
            VALUES(?,?,?,'booking',?) ON DUPLICATE KEY UPDATE id=id
        ");
        foreach ($admins as $adminId) {
            $notice->execute([
                (int)$adminId,
                'Job scope requires review',
                "Booking #{$bookingId} contains ambiguous scope terms: " . implode(', ', $screen['flagged_terms'] ?? []) . '. Review before dispatch.',
                "booking:{$bookingId}:scope-review:" . (int)$adminId,
            ]);
        }
    }

    private static function reviewColumnReady(PDO $pdo): bool {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            foreach ($pdo->query("PRAGMA table_info('bookings')")->fetchAll(PDO::FETCH_ASSOC) as $column) {
                if (($column['name'] ?? '') === 'requires_admin_review') return true;
            }
            return false;
        }
        $query = $pdo->prepare("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='requires_admin_review'
        ");
        $query->execute();
        return (int)$query->fetchColumn() === 1;
    }
}
