<?php
require_once __DIR__ . '/../cancellation_schema.php';

/** Policy receipts, cancellation cases, and durable in-app notification intents. */
final class BookingCancellation
{
    public const AGREEMENT_REQUIRED = 'Read and agree to the applicable cancellation policy before continuing.';
    public const POLICY_CHANGED = 'The cancellation policy changed. Review and agree to the current version.';
    public const HOLD = 'This booking is paused while a cancellation case is open.';
    public const CONFLICT = 'This cancellation action is no longer available. Refresh the booking.';
    public const BAD_REQUEST = 'Provide a valid cancellation reason and request.';
    public const CASE_REQUIRED = 'Use the cancellation request or early termination action for this booking.';
    public const REPLAY_CONFLICT = 'This cancellation request was already used with different details.';
    public const NO_ACCESS = 'You are not authorized to manage this cancellation case.';

    public static function isGoverned(array $booking): bool
    {
        return isset($booking['cancellation_policy_version']);
    }

    public static function configuredVersion(): ?string
    {
        $version = getenv('FIXITPRO_CANCELLATION_POLICY_VERSION');
        return $version === false || $version === '' ? null : $version;
    }

    public static function policy(PDO $pdo, string $version): ?array
    {
        if (!preg_match('/\A[A-Za-z0-9._-]{1,40}\z/', $version)) return null;
        $query = $pdo->prepare('SELECT * FROM booking_cancellation_policies WHERE version=? AND published_at<=UTC_TIMESTAMP(3)');
        $query->execute([$version]);
        $policy = $query->fetch();
        if (!$policy) return null;
        if (!hash_equals($policy['text_sha256'], hash('sha256', $policy['policy_text']))) {
            throw new RuntimeException('Cancellation policy integrity verification failed.');
        }
        return $policy;
    }

    public static function enrollment(PDO $pdo): ?array
    {
        $version = self::configuredVersion();
        if ($version === null) return null;
        $policy = self::policy($pdo, $version);
        if (!$policy) throw new RuntimeException('Configured cancellation policy is unavailable.');
        return $policy;
    }

    public static function validateAgreement(array $input, string $version): void
    {
        if (($input['cancellation_policy_version'] ?? null) !== $version) {
            throw new DomainException(self::POLICY_CHANGED, 422);
        }
        if (($input['cancellation_policy_agreed'] ?? null) !== '1') {
            throw new DomainException(self::AGREEMENT_REQUIRED, 422);
        }
    }

    public static function workerAcknowledged(PDO $pdo, int $userId, string $version): bool
    {
        $query = $pdo->prepare('SELECT id FROM booking_policy_acknowledgments WHERE worker_user_id=? AND policy_version=?' . ($pdo->inTransaction() ? ' FOR UPDATE' : ''));
        $query->execute([$userId, $version]);
        return (bool)$query->fetchColumn();
    }

    public static function acknowledge(PDO $pdo, array $policy, int $userId, string $role, int $bookingId, ?string $acceptedAt = null): void
    {
        if (!$pdo->inTransaction()) throw new LogicException('Acknowledgment requires a booking transaction.');
        $query = $pdo->prepare('INSERT INTO booking_policy_acknowledgments
            (user_id,actor_role,booking_id,policy_version,text_sha256,accepted_at)
            VALUES (?,?,?,?,?,COALESCE(?,UTC_TIMESTAMP(3)))');
        $query->execute([$userId,$role,$bookingId,$policy['version'],$policy['text_sha256'],$acceptedAt]);
    }

    public static function activeCase(PDO $pdo, array $booking, bool $lock = false): ?array
    {
        if (!self::isGoverned($booking)) return null;
        $query = $pdo->prepare('SELECT * FROM booking_cancellation_cases WHERE active_booking_id=?' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([(int)$booking['id']]);
        return $query->fetch() ?: null;
    }

    public static function assertNotHeld(PDO $pdo, array $booking): void
    {
        if (self::activeCase($pdo, $booking, true)) throw new DomainException(self::HOLD, 409);
    }

    public static function releaseEpoch(PDO $pdo, array $booking, bool $lock = false): int
    {
        if (!self::isGoverned($booking)) return 0;
        $query = $pdo->prepare("SELECT TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',closed_at) DIV 1000
            FROM booking_cancellation_cases WHERE booking_id=? AND resolution IN ('rejected','withdrawn')
            ORDER BY closed_at IS NOT NULL, closed_at DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([(int)$booking['id']]);
        $release = $query->fetchColumn();
        if ($release === null) throw new RuntimeException('Unverifiable GPS release boundary.');
        return (int)$release;
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function localTime(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('Asia/Manila'));
    }

    public static function late(array $booking, DateTimeImmutable $now): bool
    {
        return $booking['status'] === 'accepted'
            && $now > self::localTime($booking['scheduled_at'])->modify('-2 hours');
    }

    public static function afterTravel(array $booking): bool
    {
        return $booking['status'] === 'arrived' || !empty($booking['arrival_verified_at'])
            || !empty($booking['travel_started_at']) || !empty($booking['travel_started_at_ms']);
    }

    public static function enqueue(PDO $pdo, int $userId, string $title, string $message, string $type, string $key): void
    {
        if (!$pdo->inTransaction()) throw new LogicException('Outbox writes require a business transaction.');
        $query = $pdo->prepare('INSERT INTO booking_notification_outbox
            (recipient_id,title,message,type,dedupe_key,next_attempt_at,created_at)
            VALUES (?,?,?,?,?,UTC_TIMESTAMP(3),UTC_TIMESTAMP(3)) ON DUPLICATE KEY UPDATE id=id');
        $query->execute([$userId,$title,$message,$type,$key]);
    }

    public static function event(PDO $pdo, int $caseId, int $bookingId, ?int $actorId, string $role,
        string $action, string $key, string $fingerprint, string $result, string $note = '',
        ?string $cash = null, ?string $materials = null): int
    {
        $query = $pdo->prepare('INSERT INTO booking_cancellation_events
            (case_id,booking_id,actor_id,actor_role,action,request_key,fingerprint,result,note,cash_reported,materials_reported,occurred_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(3))');
        $query->execute([$caseId,$bookingId,$actorId,$role,$action,$key,$fingerprint,$result,$note,$cash,$materials]);
        return (int)$pdo->lastInsertId();
    }

    public static function notifyEvent(PDO $pdo, array $booking, int $caseId, int $eventId, string $message, bool $admins): void
    {
        $recipients = [(int)$booking['customer_id'], (int)$booking['worker_id']];
        if ($admins) {
            $recipients = array_merge($recipients, $pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_COLUMN));
        }
        foreach (array_unique($recipients) as $recipient) {
            self::enqueue($pdo, (int)$recipient, 'Booking Cancellation Update', $message, 'booking',
                'booking:' . $booking['id'] . ":cancellation:$caseId:$eventId:$recipient");
        }
    }

    public static function amount(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/', $value)) {
            throw new DomainException(self::BAD_REQUEST, 422);
        }
        return $value;
    }

    /**
     * The location and status queries use these fields in their booking snapshot.
     * Only a schema with no cancellation markers may use the legacy projection.
     */
    public static function trackingFields(PDO $pdo): string
    {
        $metadata = cancellationSchemaMarkers($pdo);
        if (!(bool)$metadata['has_version']) {
            if ((bool)$metadata['has_tables'] || (bool)$metadata['has_markers'] || self::configuredVersion() !== null) {
                throw new RuntimeException('Incomplete cancellation schema.');
            }
            return '0 AS cancellation_hold, 0 AS released_ms, 0 AS release_unknown';
        }
        return "EXISTS(SELECT 1 FROM booking_cancellation_cases WHERE booking_id=b.id
                    AND state IN ('pending_counterparty','pending_admin')) AS cancellation_hold,
                (SELECT MAX(TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',closed_at) DIV 1000)
                    FROM booking_cancellation_cases WHERE booking_id=b.id AND resolution IN ('rejected','withdrawn')) AS released_ms,
                EXISTS(SELECT 1 FROM booking_cancellation_cases WHERE booking_id=b.id
                    AND resolution IN ('rejected','withdrawn') AND closed_at IS NULL) AS release_unknown";
    }

    public static function trackingEligible(array $booking): bool
    {
        return $booking['status'] === 'accepted' && !empty($booking['travel_started_at'])
            && !empty($booking['travel_started_at_ms']) && empty($booking['proposed_time'])
            && (bool)$booking['customer_active'] && (bool)$booking['worker_active']
            && (bool)$booking['worker_verified'] && !empty($booking['email_verified_at'])
            && !(bool)$booking['other_active'];
    }

    public static function installed(PDO $pdo): bool
    {
        $query = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
            ('booking_cancellation_cases','booking_cancellation_events','booking_notification_outbox')");
        return (int)$query->fetchColumn() === 3;
    }
}
