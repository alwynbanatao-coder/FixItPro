<?php
require_once __DIR__ . '/BookingPricing.php';
/**
 * FixItPro — Shared Appointment & Scheduling Validator
 *
 * Enforces unified scheduling policies across:
 * 1. Booking creation
 * 2. Worker acceptance
 * 3. Reschedule proposals
 * 4. Customer acceptance of proposals
 * 5. Available-slot generation
 */

class AppointmentValidator {
    public const STANDARD_SLOTS = [
        '08:00', '10:00', '13:00', '15:00', '17:00'
    ];

    private PDO $pdo;
    private Closure $clock;

    public function __construct(PDO $pdo, ?callable $clock = null) {
        $this->pdo = $pdo;
        $this->clock = $clock === null ? static fn(): int => time() : Closure::fromCallable($clock);
    }

    public static function isPendingRequestExpired(array $booking, ?int $now = null): bool {
        $deadline = self::pendingRequestDeadline($booking);
        return $deadline === null || ($now ?? time()) >= $deadline;
    }

    /** Stored DATETIME values use the application's Asia/Manila timezone. */
    public static function pendingRequestDeadline(array $booking): ?int {
        if (!empty($booking['pending_expires_at'])) {
            $expiresAt = strtotime((string)$booking['pending_expires_at']);
            return $expiresAt === false ? null : $expiresAt;
        }
        $createdTs = strtotime((string)($booking['created_at'] ?? ''));
        $scheduledTs = strtotime((string)($booking['scheduled_at'] ?? ''));
        if (!$createdTs || !$scheduledTs) {
            return null;
        }
        $maxPendingSec = (defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24) * 3600;
        return min($createdTs + $maxPendingSec, $scheduledTs);
    }

    public static function isBookableByAvailability(bool $isAvailable, ?bool $acceptsAdvanceBooking): bool {
        return $isAvailable || ($acceptsAdvanceBooking ?? true);
    }

    /**
     * Haversine distance calculator in kilometers.
     */
    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float {
        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Retrieve worker user and profile data ensuring user ID and profile ID distinction.
     */
    public function getWorkerContext(int $workerUserId): ?array {
        $stmt = $this->pdo->prepare("
            SELECT u.id AS user_id, u.name, u.role, u.is_active, u.is_verified, u.email_verified_at,
                   wp.id AS profile_id, wp.hourly_rate, wp.minimum_billable_hours, wp.is_available, wp.accepts_advance_booking,
                   wp.service_radius_km, wp.service_lat, wp.service_lng, wp.lat AS profile_lat, wp.lng AS profile_lng
            FROM users u
            JOIN worker_profiles wp ON wp.user_id = u.id
            WHERE u.id = ? AND u.role = 'worker'
        ");
        $stmt->execute([$workerUserId]);
        $worker = $stmt->fetch();
        return $worker ?: null;
    }

    /**
     * Check if a proposed appointment time has a valid standard start time.
     */
    public static function isStandardSlot(string $timeStr): bool {
        $timePart = substr($timeStr, 0, 5);
        return in_array($timePart, self::STANDARD_SLOTS, true);
    }

    /**
     * Comprehensive validation of an appointment interval.
     *
     * @param int $workerUserId  users.id of the worker
     * @param string $scheduledAt 'YYYY-MM-DD HH:MM:SS'
     * @param array $options [
     *     'exclude_booking_id' => int|null,
     *     'customer_id'        => int|null,
     *     'category_id'        => int|null,
     *     'lat'                => float|null,
     *     'lng'                => float|null,
     *     'is_reschedule'      => bool,
     *     'for_slot_view'      => bool,
     * ]
     * @return array ['valid' => bool, 'reason' => string]
     */
    public function validateAppointment(int $workerUserId, string $scheduledAt, array $options = []): array {
        $accepting = ($options['context'] ?? 'creation') === 'acceptance';
        try {
            $durationHours = array_key_exists('estimated_duration_hours', $options)
                ? BookingPricing::estimatedDuration($options['estimated_duration_hours']) : 2;
        } catch (InvalidArgumentException $exception) {
            return ['valid'=>false, 'reason'=>$exception->getMessage()];
        }
        $scheduledTs = strtotime($scheduledAt);
        if (!$scheduledTs) {
            return ['valid' => false, 'reason' => 'Invalid date and time selected.'];
        }

        $dateStr = date('Y-m-d', $scheduledTs);
        $timeStr = date('H:i', $scheduledTs);
        $now = ($this->clock)();
        $todayStr = date('Y-m-d', $now);
        if ($accepting && $scheduledTs <= $now) {
            return ['valid'=>false, 'reason'=>'The scheduled appointment has already started.'];
        }

        // 1. Standard Start Time
        if (!self::isStandardSlot($timeStr)) {
            return ['valid' => false, 'reason' => 'Appointments must begin at standard start times: ' . implode(', ', self::STANDARD_SLOTS) . '.'];
        }

        // 2. Horizon checks
        if ($dateStr < $todayStr) {
            return ['valid' => false, 'reason' => 'Cannot schedule appointments in the past.'];
        }
        $maxHorizonDays = defined('BOOKING_MAX_HORIZON_DAYS') ? BOOKING_MAX_HORIZON_DAYS : 30;
        $maxDateStr = date('Y-m-d', strtotime("+{$maxHorizonDays} days", $now));
        if ($dateStr > $maxDateStr) {
            return ['valid' => false, 'reason' => "Bookings can only be scheduled up to {$maxHorizonDays} days in advance."];
        }

        // 3. Worker Eligibility & Profile
        $worker = $this->getWorkerContext($workerUserId);
        if (!$worker) {
            return ['valid' => false, 'reason' => 'Worker profile not found.'];
        }
        if (!$worker['is_active'] || !$worker['is_verified'] || empty($worker['email_verified_at'])) {
            return ['valid' => false, 'reason' => 'The selected worker is not verified or currently active.'];
        }

        $isOnline = (bool)$worker['is_available'];
        $acceptsAdvance = (bool)($worker['accepts_advance_booking'] ?? 1);
        $profileId = (int)$worker['profile_id'];

        // 4. Offline & Advance Booking Policy
        if (!self::isBookableByAvailability($isOnline, $worker['accepts_advance_booking'] !== null ? $acceptsAdvance : null)) {
            return ['valid' => false, 'reason' => 'Worker is offline and not accepting advance bookings.'];
        }
        if (!$accepting && !$isOnline && $dateStr === $todayStr) {
            return ['valid' => false, 'reason' => 'Worker is offline today. Please choose a future date for advance booking.'];
        }

        // 5. Lead Time
        $leadHours = defined('BOOKING_MIN_LEAD_HOURS') ? BOOKING_MIN_LEAD_HOURS : 1;
        $minLeadSeconds = $leadHours * 3600;
        if (!$accepting && $isOnline && $scheduledTs <= ($now + $minLeadSeconds)) {
            return ['valid' => false, 'reason' => "Appointments must be scheduled at least {$leadHours} hour(s) in advance."];
        }
        if (!$accepting && !$isOnline && $scheduledTs < strtotime('tomorrow', strtotime($todayStr))) {
            return ['valid' => false, 'reason' => 'Advance booking must be scheduled for tomorrow or later because the worker is offline.'];
        }

        // 6. Blackout Dates
        $blackoutStmt = $this->pdo->prepare('SELECT 1 FROM worker_unavailable_dates WHERE worker_id = ? AND unavailable_date = ? LIMIT 1');
        $blackoutStmt->execute([$profileId, $dateStr]);
        if ($blackoutStmt->fetchColumn()) {
            return ['valid' => false, 'reason' => 'Worker marked this date unavailable.'];
        }

        // 7. Weekly Working Hours Boundary
        $weekday = (int)date('w', $scheduledTs);
        $schedStmt = $this->pdo->prepare('SELECT is_working, start_time, end_time FROM worker_schedule WHERE worker_id = ? AND weekday = ? LIMIT 1');
        $schedStmt->execute([$profileId, $weekday]);
        $scheduleRow = $schedStmt->fetch();

        // "Missing weekly hours mean closed"
        if (!$scheduleRow || !(bool)$scheduleRow['is_working']) {
            return ['valid' => false, 'reason' => 'Worker is not scheduled to work on this day.'];
        }

        $durationMinutes = $durationHours * 60;
        $appointmentEndTs = $scheduledTs + ($durationMinutes * 60);

        $shiftStart = substr((string)$scheduleRow['start_time'], 0, 5);
        $shiftEnd   = substr((string)$scheduleRow['end_time'], 0, 5);
        $slotStart  = date('H:i', $scheduledTs);
        $slotEnd    = date('H:i', $appointmentEndTs);

        // "The entire interval must fit the worker’s working hours"
        if ($slotStart < $shiftStart || $appointmentEndTs > strtotime($dateStr . ' ' . $shiftEnd . ':00')) {
            return ['valid' => false, 'reason' => "Appointment interval ({$slotStart} - {$slotEnd}) falls outside the worker’s working hours ({$shiftStart} - {$shiftEnd})."];
        }

        // 8. Offered Service Category
        $categoryId = $options['category_id'] ?? null;
        if ($categoryId !== null) {
            $catStmt = $this->pdo->prepare('
                SELECT c.name FROM worker_services ws
                JOIN categories c ON c.id = ws.category_id
                WHERE ws.worker_id = ? AND ws.category_id = ? AND c.is_active = 1
                LIMIT 1
            ');
            $catStmt->execute([$profileId, (int)$categoryId]);
            if (!$catStmt->fetchColumn()) {
                return ['valid' => false, 'reason' => 'The selected worker does not offer this service category.'];
            }
        }

        // 9. Job Location, Bacolod Boundary & Service Radius
        $lat = $options['lat'] ?? null;
        $lng = $options['lng'] ?? null;
        if ($lat !== null && $lng !== null) {
            if (function_exists('isWithinBacolodBoundary') && !isWithinBacolodBoundary((float)$lat, (float)$lng)) {
                return ['valid' => false, 'reason' => 'The requested booking location is outside the Bacolod City service boundary. FixItPro exclusively serves Bacolod City.'];
            }

            $radiusKm = (isset($worker['service_radius_km']) && $worker['service_radius_km'] !== null) ? (float)$worker['service_radius_km'] : 0.0;
            if ($radiusKm > 0) {
                $baseLat = $worker['service_lat'] ?? $worker['profile_lat'];
                $baseLng = $worker['service_lng'] ?? $worker['profile_lng'];
                if ($baseLat !== null && $baseLng !== null) {
                    $dist = self::haversine((float)$lat, (float)$lng, (float)$baseLat, (float)$baseLng);
                    if ($dist > $radiusKm) {
                        return ['valid' => false, 'reason' => "The service address is outside this worker’s operating radius (" . round($dist, 1) . " km away; maximum radius is {$radiusKm} km)."];
                    }
                }
            }
        }

        // 10. Interval Overlap & Buffer Conflicts with Active Bookings
        $excludeBookingId = (int)($options['exclude_booking_id'] ?? 0);
        $travelBufferMinutes = defined('BOOKING_TRAVEL_BUFFER_MINUTES') ? BOOKING_TRAVEL_BUFFER_MINUTES : 0;
        $bufferSec = $travelBufferMinutes * 60;
        $durationSec = $durationMinutes * 60;

        // Query active bookings for worker within +/- 24 hours of scheduled date
        $windowStart = date('Y-m-d H:i:s', $scheduledTs - 86400);
        $windowEnd   = date('Y-m-d H:i:s', $scheduledTs + 86400);

        $sql = "
            SELECT id, scheduled_at, status, created_at, updated_at, pending_expires_at, estimated_duration_hours
            FROM bookings
            WHERE worker_id = ?
              AND status IN ('pending', 'accepted', 'arrived', 'in_progress', 'reschedule_requested', 'overdue')
              AND scheduled_at BETWEEN ? AND ?
        ";
        $params = [$workerUserId, $windowStart, $windowEnd];
        if ($excludeBookingId > 0) {
            $sql .= " AND id <> ?";
            $params[] = $excludeBookingId;
        }

        $bStmt = $this->pdo->prepare($sql);
        $bStmt->execute($params);
        $activeBookings = $bStmt->fetchAll();

        foreach ($activeBookings as $b) {
            // "Expired unanswered requests do not block available slots"
            if ($b['status'] === 'pending' && self::isPendingRequestExpired($b, $now)) {
                continue;
            }

            $bStartTs = strtotime($b['scheduled_at']);
            $bEndTs   = $bStartTs + (int)(BookingPricing::reservationHours($b) * 3600);

            // Two intervals overlap if max(start1, start2) < min(end1 + buffer, end2 + buffer)
            $overlap = ($scheduledTs < ($bEndTs + $bufferSec)) && ($bStartTs < ($appointmentEndTs + $bufferSec));
            if ($overlap) {
                return [
                    'valid' => false,
                    'reason' => 'Worker has a conflicting appointment or buffer interval booked at this time.'
                ];
            }
        }

        // 11. Customer Duplicate / Conflicting Booking Check
        $customerId = (int)($options['customer_id'] ?? 0);
        if ($customerId > 0) {
            $custSql = "
                SELECT id, scheduled_at, status, created_at, pending_expires_at, estimated_duration_hours FROM bookings
                WHERE customer_id = ?
                  AND worker_id = ?
                  AND status IN ('pending', 'accepted')
                  AND scheduled_at BETWEEN ? AND ?
            ";
            $custParams = [$customerId, $workerUserId, $windowStart, $windowEnd];
            if ($excludeBookingId > 0) {
                $custSql .= " AND id <> ?";
                $custParams[] = $excludeBookingId;
            }
            $custStmt = $this->pdo->prepare($custSql);
            $custStmt->execute($custParams);
            foreach ($custStmt->fetchAll() as $cb) {
                if ($cb['status'] === 'pending' && self::isPendingRequestExpired($cb, $now)) {
                    continue;
                }
                $cbStartTs = strtotime($cb['scheduled_at']);
                $cbEndTs   = $cbStartTs + (int)(BookingPricing::reservationHours($cb) * 3600);
                if (($scheduledTs < ($cbEndTs + $bufferSec)) && ($cbStartTs < ($appointmentEndTs + $bufferSec))) {
                    return [
                        'valid' => false,
                        'reason' => 'You already have an active appointment booked with this worker around that time.'
                    ];
                }
            }
        }

        return ['valid' => true, 'reason' => ''];
    }
}
