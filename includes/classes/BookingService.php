<?php
require_once __DIR__ . '/../upload_helper.php';
require_once __DIR__ . '/AppointmentValidator.php';

class BookingService {
    public const STATUS_PENDING              = 'pending';
    public const STATUS_ACCEPTED             = 'accepted';
    public const STATUS_ARRIVED              = 'arrived';
    public const STATUS_IN_PROGRESS          = 'in_progress';
    public const STATUS_COMPLETED            = 'completed';
    public const STATUS_CANCELLED            = 'cancelled';
    public const STATUS_RESCHEDULE_REQUESTED = 'reschedule_requested';
    public const STATUS_DECLINED             = 'declined';
    public const STATUS_OVERDUE              = 'overdue';


    public const STANDARD_SLOTS = AppointmentValidator::STANDARD_SLOTS;

    public const ALLOWED_TRANSITIONS = [
        self::STATUS_PENDING => [
            self::STATUS_ACCEPTED,
            self::STATUS_CANCELLED,             // Cancel
            self::STATUS_DECLINED,              // Worker declines advance booking
            self::STATUS_RESCHEDULE_REQUESTED,  // Worker requests new time
        ],

        self::STATUS_RESCHEDULE_REQUESTED => [
            self::STATUS_ACCEPTED,              // Customer accepts new time
            self::STATUS_PENDING,               // Customer rejects or proposal expires
            self::STATUS_OVERDUE,               // Original appointment passed before proposal closure
            self::STATUS_CANCELLED,             // Cancellation
        ],
        self::STATUS_ACCEPTED => [
            self::STATUS_ARRIVED,
            self::STATUS_CANCELLED,             // Cancellation
        ],
        self::STATUS_ARRIVED => [
            self::STATUS_IN_PROGRESS,
            self::STATUS_CANCELLED,             // Admin cancellation
        ],
        self::STATUS_IN_PROGRESS => [
            self::STATUS_COMPLETED,
            self::STATUS_CANCELLED,             // Admin cancellation
        ],
        self::STATUS_COMPLETED => [],           // Terminal state
        self::STATUS_CANCELLED => [],           // Terminal state
        self::STATUS_DECLINED  => [],           // Terminal state
        self::STATUS_OVERDUE   => [
            self::STATUS_CANCELLED,             // Explicit administrator resolution
        ],
    ];

    private PDO $pdo;
    private int $userId;
    private string $role;

    public function __construct(PDO $pdo, int $userId, string $role) {
        $this->pdo = $pdo;
        $this->userId = $userId;
        $this->role = $role;
    }

    public static function canTransition(string $from, string $to): bool {
        $allowed = self::ALLOWED_TRANSITIONS[$from] ?? [];
        return in_array($to, $allowed, true);
    }

    private function notify(int $userId, string $title, string $message, string $type, string $dedupeKey): void {
        $stmt = $this->pdo->prepare("INSERT IGNORE INTO notifications (user_id, title, message, type, dedupe_key) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$userId, $title, $message, $type, $dedupeKey]);
    }

    private function atomically(callable $operation) {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function updateStatus(int $bookingId, string $status, ?string $currentStatus = null, ?string $reason = null): void {
        if ($currentStatus !== null && !self::canTransition($currentStatus, $status)) {
            $isAdmin = ($this->role === 'admin' || (defined('ROLE_ADMIN') && $this->role === ROLE_ADMIN));
            if (!$isAdmin) {
                throw new Exception("Invalid status transition from '$currentStatus' to '$status'.");
            }
        }
        $sql = 'UPDATE bookings SET status=?, updated_at=NOW() WHERE id=?';
        $params = [$status, $bookingId];
        if ($currentStatus !== null) {
            $sql .= ' AND status=?';
            $params[] = $currentStatus;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) {
            throw new Exception('This booking was already updated. Refresh the page and review its current status.');
        }
        $history = $this->pdo->prepare('INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)');
        $changedBy = $this->userId > 0 ? $this->userId : null;
        $history->execute([$bookingId, $currentStatus, $status, $changedBy, $this->role, $reason]);
    }

    /**
     * Inspect and generate available time slots for a worker on a specific date.
     */
    public function getAvailableSlots(int $workerId, string $date): array {
        $timestamp = strtotime($date);
        if (!$timestamp) {
            throw new InvalidArgumentException("Invalid date format.");
        }
        $todayStr = date('Y-m-d');
        if ($date < $todayStr) {
            throw new InvalidArgumentException("Cannot view slots for past dates.");
        }
        $maxHorizonDays = defined('BOOKING_MAX_HORIZON_DAYS') ? BOOKING_MAX_HORIZON_DAYS : 30;
        $maxDate = date('Y-m-d', strtotime("+{$maxHorizonDays} days"));
        if ($date > $maxDate) {
            throw new InvalidArgumentException("Bookings can only be scheduled up to {$maxHorizonDays} days in advance.");
        }

        $validator = new AppointmentValidator($this->pdo);
        $worker = $validator->getWorkerContext($workerId);
        if (!$worker) {
            throw new Exception("Worker not found or inactive.");
        }

        $isOnline = (bool)$worker['is_available'];
        $acceptsAdvance = (bool)($worker['accepts_advance_booking'] ?? 1);

        $slots = [];

        foreach (AppointmentValidator::STANDARD_SLOTS as $slotTime) {
            $slotDateTimeStr = $date . ' ' . $slotTime . ':00';
            $slotTimestamp = strtotime($slotDateTimeStr);
            $label = date('h:i A', $slotTimestamp);

            $validation = $validator->validateAppointment($workerId, $slotDateTimeStr, [
                'for_slot_view' => true,
            ]);

            if ($validation['valid']) {
                $slots[] = [
                    'time'      => $slotTime,
                    'label'     => $label,
                    'datetime'  => $slotDateTimeStr,
                    'available' => true,
                    'status'    => 'available',
                    'reason'    => '',
                ];
            } else {
                $reason = $validation['reason'];
                $status = 'unavailable';

                if (stripos($reason, 'past') !== false || stripos($reason, 'in advance') !== false || stripos($reason, 'tomorrow') !== false) {
                    $status = 'past';
                } elseif (stripos($reason, 'conflicting') !== false || stripos($reason, 'booked') !== false) {
                    $status = 'booked';
                }

                $slots[] = [
                    'time'      => $slotTime,
                    'label'     => $label,
                    'datetime'  => $slotDateTimeStr,
                    'available' => false,
                    'status'    => $status,
                    'reason'    => $reason,
                ];
            }
        }

        $availableCount = count(array_filter($slots, fn($s) => $s['available']));

        return [
            'worker_id'               => $workerId,
            'worker_name'             => $worker['name'],
            'is_available'            => $isOnline,
            'is_online'               => $isOnline,
            'accepts_advance_booking' => $acceptsAdvance,
            'hourly_rate'             => (float)$worker['hourly_rate'],
            'date'                    => $date,
            'slots'                   => $slots,
            'available_count'         => $availableCount,
            'total_slots'             => count($slots),
        ];
    }

    /**
     * Concurrency-safe booking creation using ACID transactions and row locking.
     *
     * @param bool $isAdvanceBooking  true when the worker was offline at submission time.
     *                                Skips the is_available check; verifies accepts_advance_booking;
     *                                enforces date >= tomorrow.
     */
    public function createBooking(
        int $customerId,
        int $workerId,
        int $categoryId,
        string $scheduledAt,
        string $description,
        string $address,
        ?float $lat,
        ?float $lng,
        ?array $photoFile = null,
        bool $isAdvanceBooking = false
    ): array {
        if (!$customerId || !$workerId || !$categoryId) {
            throw new InvalidArgumentException("Missing customer, worker, or service category.");
        }

        $description = trim($description);
        $address     = trim($address);

        if (mb_strlen($description) < 5) {
            throw new InvalidArgumentException("Please provide a detailed job description of at least 5 characters.");
        }
        if (empty($address)) {
            throw new InvalidArgumentException("Please provide a complete service address.");
        }

        $scheduledTimestamp = strtotime($scheduledAt);
        if (!$scheduledTimestamp) {
            throw new InvalidArgumentException("Invalid date and time selected.");
        }

        if (($lat === null) !== ($lng === null)) {
            throw new InvalidArgumentException('The service location must include both latitude and longitude.');
        }

        // Verify Bacolod Boundary
        if ($lat !== null && $lng !== null && function_exists('isWithinBacolodBoundary')) {
            if (!isWithinBacolodBoundary($lat, $lng)) {
                throw new InvalidArgumentException("The requested booking location is outside the Bacolod City service boundary. FixItPro exclusively serves Bacolod City.");
            }
        }

        // Verify Worker
        $wStmt = $this->pdo->prepare("
            SELECT u.id, u.is_verified, u.email_verified_at
            FROM users u
            JOIN worker_profiles wp ON wp.user_id = u.id
            WHERE u.id = ? AND u.role = 'worker' AND u.is_active = 1
        ");
        $wStmt->execute([$workerId]);
        $worker = $wStmt->fetch();
        if (!$worker || !$worker['is_verified'] || empty($worker['email_verified_at'])) {
            throw new Exception("The selected worker is not verified or cannot accept bookings.");
        }

        // Handle Optional Job Photo Upload
        $jobPhotoPath = null;
        if ($photoFile && isset($photoFile['error']) && $photoFile['error'] === UPLOAD_ERR_OK) {
            try {
                $jobPhotoPath = handleSecureUpload($photoFile, 'jobs', ['image/jpeg', 'image/png', 'image/webp']);
            } catch (Throwable $e) {
                throw new InvalidArgumentException($e->getMessage());
            }
        }

        $combinedNotes = $description;

        // ── Transaction with Pessimistic Row Locking (FOR UPDATE) ──
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $workerLock = $this->pdo->prepare('SELECT id, is_available, accepts_advance_booking, hourly_rate, service_radius_km, service_lat, service_lng, lat, lng FROM worker_profiles WHERE user_id = ? FOR UPDATE');
            $workerLock->execute([$workerId]);
            $lockedWorker = $workerLock->fetch();
            if (!$lockedWorker) {
                throw new Exception('The selected worker is no longer available for booking.');
            }

            // Restrict CUSTOMER if their booking privileges are suspended due to 3 or more upheld complaints
            $custRestrStmt = $this->pdo->prepare("SELECT booking_restricted_until FROM users WHERE id = ?");
            $custRestrStmt->execute([$customerId]);
            $restrictedUntil = $custRestrStmt->fetchColumn();
            if ($restrictedUntil && strtotime($restrictedUntil) > time()) {
                $untilFormatted = date('F j, Y, g:i A', strtotime($restrictedUntil));
                throw new Exception("Your booking privileges are temporarily suspended until {$untilFormatted} due to upheld disputes against your account. Please contact customer support if you believe this is in error.");
            }

            $bookingPrice = (float)$lockedWorker['hourly_rate'];
            $isAdvanceBooking = !(bool)$lockedWorker['is_available'];
            $pendingExpiryHours = defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24;
            $pendingExpiresAt = date('Y-m-d H:i:s', min(time() + $pendingExpiryHours * 3600, $scheduledTimestamp));

            // Shared Appointment Validator re-check under lock
            $validator = new AppointmentValidator($this->pdo);
            $validation = $validator->validateAppointment($workerId, $scheduledAt, [
                'customer_id' => $customerId,
                'category_id' => $categoryId,
                'lat'         => $lat,
                'lng'         => $lng,
            ]);
            if (!$validation['valid']) {
                throw new Exception($validation['reason']);
            }

            // The worker-profile lock serializes booking writes; the shared validator
            // applies the same active-reservation rules as slot availability.
            $ins = $this->pdo->prepare("
                INSERT INTO bookings
                    (customer_id, worker_id, category_id, scheduled_at, pending_expires_at, address, lat, lng, notes, job_photo, status, is_advance_booking, total_price, duration_hours)
                VALUES 
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, 1.0)
            ");
            $ins->execute([
                $customerId,
                $workerId,
                $categoryId,
                $scheduledAt,
                $pendingExpiresAt,
                $address,
                $lat,
                $lng,
                $combinedNotes,
                $jobPhotoPath,
                $isAdvanceBooking ? 1 : 0,
                $bookingPrice,
            ]);
            $newBookingId = (int)$this->pdo->lastInsertId();

            $history = $this->pdo->prepare('INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,NULL,?,?,?,?)');
            $history->execute([$newBookingId, 'pending', $customerId, $this->role, $isAdvanceBooking ? 'Advance booking request submitted (worker was offline).' : 'Booking request submitted.']);

            // 4. Notify Worker
            $custStmt = $this->pdo->prepare("SELECT name FROM users WHERE id=?");
            $custStmt->execute([$customerId]);
            $custName = $custStmt->fetchColumn() ?: 'A customer';
            $workerStmt = $this->pdo->prepare('SELECT name FROM users WHERE id=?');
            $workerStmt->execute([$workerId]);
            $workerName = $workerStmt->fetchColumn() ?: 'your selected worker';

            $svcStmt = $this->pdo->prepare('SELECT name FROM categories WHERE id = ?');
            $svcStmt->execute([$categoryId]);
            $serviceName = $svcStmt->fetchColumn() ?: 'Home Service';

            if ($isAdvanceBooking) {
                // Advance booking notification — worker was offline at submission
                $this->notify(
                    $workerId,
                    'New Advance Booking Request',
                    "$custName requested $serviceName: \"" . mb_substr($description, 0, 160) . "\" at $address on " . date('M d, g:i A', $scheduledTimestamp) . ". Log in to accept or decline.",
                    'booking',
                    "booking:$newBookingId:pending:$workerId"
                );
                $this->notify(
                    $customerId,
                    'Advance Booking Request Submitted',
                    "Your advance booking request was sent to $workerName. They are currently offline and will confirm when they log back in. You can track the status in Booking History.",
                    'booking',
                    "booking:$newBookingId:pending:$customerId"
                );
            } else {
                $this->notify(
                    $workerId,
                    'New Booking Request',
                    "$custName requested $serviceName: \"" . mb_substr($description, 0, 160) . "\" at $address on " . date('M d, g:i A', $scheduledTimestamp),
                    'booking',
                    "booking:$newBookingId:pending:$workerId"
                );
                $this->notify(
                    $customerId,
                    'Booking Request Submitted',
                    'Your request was sent to ' . $workerName . ' for review. You can track updates in Booking History.',
                    'booking',
                    "booking:$newBookingId:pending:$customerId"
                );
            }

            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return [
                'success'            => true,
                'booking_id'         => $newBookingId,
                'scheduled_at'       => $scheduledAt,
                'job_photo'          => $jobPhotoPath,
                'is_advance_booking' => $isAdvanceBooking,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($jobPhotoPath !== null) {
                $uploadPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
                    . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $jobPhotoPath);
                if (is_file($uploadPath)) {
                    unlink($uploadPath);
                }
            }
            throw $e;
        }
    }

    public function accept(array $booking): string {
        return $this->atomically(function () use ($booking): string {
            // 1. Lock worker profile FOR UPDATE
            $wLock = $this->pdo->prepare('SELECT id, is_available, accepts_advance_booking FROM worker_profiles WHERE user_id = ? FOR UPDATE');
            $wLock->execute([(int)$booking['worker_id']]);
            $worker = $wLock->fetch();
            if (!$worker) {
                throw new Exception("Worker profile not found.");
            }

            // 2. Lock booking row FOR UPDATE
            $bLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bLock->execute([(int)$booking['id']]);
            $currentBooking = $bLock->fetch();
            if (!$currentBooking || $currentBooking['status'] !== 'pending') {
                throw new Exception("Only pending bookings can be accepted.");
            }

            // Check if request has expired
            if (AppointmentValidator::isPendingRequestExpired($currentBooking)) {
                throw new Exception("This booking request has expired and can no longer be accepted.");
            }

            // Validate appointment availability excluding this booking
            $validator = new AppointmentValidator($this->pdo);
            $res = $validator->validateAppointment((int)$currentBooking['worker_id'], $currentBooking['scheduled_at'], [
                'exclude_booking_id' => (int)$currentBooking['id'],
                'customer_id'        => (int)$currentBooking['customer_id'],
                'category_id'        => (int)$currentBooking['category_id'],
                'lat'                => $currentBooking['lat'] !== null ? (float)$currentBooking['lat'] : null,
                'lng'                => $currentBooking['lng'] !== null ? (float)$currentBooking['lng'] : null,
            ]);
            if (!$res['valid']) {
                throw new Exception("Cannot accept booking: " . $res['reason']);
            }

            $newStatus = 'accepted';
            $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status']);
            $this->notify($currentBooking['customer_id'], 'Booking Accepted', 'Your worker accepted the request. Keep the scheduled time available and use Track for appointment updates.', 'booking', 'booking:' . $currentBooking['id'] . ':accepted:' . $currentBooking['customer_id']);
            return $newStatus;
        });
    }

    public function decline(array $booking, string $reason): string {
        return $this->atomically(function () use ($booking, $reason): string {
        if ($booking['status'] !== 'pending') {
            throw new Exception("Only pending bookings can be declined.");
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new Exception("A reason is required to decline a booking.");
        }

        $newStatus = self::STATUS_DECLINED;
        $msg = 'Sorry, the worker is unavailable. Please try another worker.';
        
        if ($reason) {
            $msg = 'Worker declined: "' . mb_substr($reason, 0, 100) . '"';
            $existingNotes = $booking['notes'] ? $booking['notes'] . "\n\n" : "";
            $stmt = $this->pdo->prepare("UPDATE bookings SET notes=? WHERE id=?");
            $stmt->execute([$existingNotes . "Declined Reason: " . $reason, $booking['id']]);
        }

        $this->updateStatus($booking['id'], $newStatus, $booking['status'], $reason);
        $this->notify($booking['customer_id'], 'Booking Declined', $msg . ' You can submit a new request with another available worker.', 'booking', 'booking:' . $booking['id'] . ':declined:' . $booking['customer_id']);
        return $newStatus;
        });
    }

    public function cancel(array $booking, string $reason = ''): string {
        return $this->atomically(function () use ($booking, $reason): string {
        $currentBooking = $this->lockBookingForUpdate((int)$booking['id']);
        if (!$currentBooking) {
            throw new Exception('Booking no longer exists or its worker profile is unavailable.');
        }
        $allowedStatuses = ['pending', 'accepted', 'reschedule_requested'];
        $isAdmin = ($this->role === ROLE_ADMIN || $this->role === 'admin');
        $isWorker = ($this->role === ROLE_WORKER || $this->role === 'worker');
        if ($isWorker && $currentBooking['status'] !== 'accepted') {
            throw new Exception('Workers may cancel an accepted booking only before arrival.');
        }
        if (!$isAdmin && !$isWorker && !in_array($currentBooking['status'], $allowedStatuses, true)) {
            throw new Exception("This booking cannot be cancelled at its current status.");
        }
        $reason = trim($reason);
        if ($isWorker && $reason === '') {
            throw new Exception('A reason is required to cancel an accepted booking.');
        }
        $isLateWorkerCancellation = false;
        if ($isWorker) {
            $lateCheck = $this->pdo->prepare('SELECT ? <= DATE_ADD(NOW(), INTERVAL 2 HOUR)');
            $lateCheck->execute([$currentBooking['scheduled_at']]);
            $isLateWorkerCancellation = (bool)$lateCheck->fetchColumn();
        }
        $historyReason = $isWorker ? $reason : null;
        if ($isLateWorkerCancellation) {
            $historyReason = 'Late cancellation (within 2 hours of scheduled time). Reason: ' . $reason;
        }
        
        $newStatus = 'cancelled';
        $cancelledBy = $isAdmin ? 'admin' : ($isWorker ? 'worker' : ($this->role === ROLE_CUSTOMER ? 'customer' : 'system'));
        $stmt = $this->pdo->prepare('UPDATE bookings SET cancelled_by=?, proposed_time=NULL, proposal_expires_at=NULL, pending_expires_at=NULL, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?');
        $stmt->execute([$cancelledBy, (int)$currentBooking['id']]);
        $this->updateStatus((int)$currentBooking['id'], $newStatus, $currentBooking['status'], $historyReason);
        $this->pdo->prepare("UPDATE booking_arrival_requests SET status='rejected', resolved_by=?, resolved_actor_role=?, resolution_reason='Booking cancelled before manual arrival could be confirmed.', resolved_at=NOW() WHERE booking_id=? AND status='pending'")
            ->execute([$this->userId, $this->role, (int)$currentBooking['id']]);
        $actor = $isAdmin ? 'An administrator' : ($this->role === 'customer' ? 'The customer' : 'The worker');
        if ($isWorker) {
            $categoryStmt = $this->pdo->prepare('SELECT category_id FROM bookings WHERE id=?');
            $categoryStmt->execute([(int)$currentBooking['id']]);
            $categoryId = (int)$categoryStmt->fetchColumn();
            $rebookUrl = defined('BASE_URL')
                ? BASE_URL . '/customer/book.php?category=' . $categoryId
                : '/customer/book.php?category=' . $categoryId;
            $lateLabel = $isLateWorkerCancellation ? ' This was a late cancellation within two hours of the scheduled time.' : '';
            $message = 'The worker cancelled this booking.' . $lateLabel
                . ' Reason: ' . $reason
                . ' You can rebook with another available worker. Rebook with another worker: ' . $rebookUrl;
        } else {
            $message = $actor . ' cancelled this booking. Contact support if you believe this was done in error.';
        }
        $recipients = $isAdmin ? [$currentBooking['customer_id'], $currentBooking['worker_id']] : [($this->role === 'customer') ? $currentBooking['worker_id'] : $currentBooking['customer_id']];
        foreach (array_unique($recipients) as $recipientId) {
            $this->notify((int)$recipientId, 'Booking Cancelled', $message, 'booking', 'booking:' . $currentBooking['id'] . ':cancelled:' . $recipientId);
        }
        return $newStatus;
        });
    }

    public function fileWorkerNoShowComplaint(int $bookingId, string $subject, string $description): int {
        return $this->atomically(function () use ($bookingId, $subject, $description): int {
            if ($this->role !== ROLE_CUSTOMER) {
                throw new Exception('Only the customer can file a worker no-show complaint.');
            }

            $booking = $this->lockBookingForUpdate($bookingId);
            if (!$booking || (int)$booking['customer_id'] !== $this->userId) {
                throw new Exception('Booking not found or you are not authorized to report it.');
            }
            if ($booking['status'] !== self::STATUS_ACCEPTED) {
                throw new Exception('Worker no-show complaints are only available for accepted bookings with no recorded arrival.');
            }

            $arrivalStmt = $this->pdo->prepare("
                SELECT COUNT(*) FROM booking_arrival_requests
                WHERE booking_id=? AND status='approved'
            ");
            $arrivalStmt->execute([$bookingId]);
            if ((int)$arrivalStmt->fetchColumn() > 0) {
                throw new Exception('A recorded arrival prevents filing a worker no-show complaint.');
            }
            if (!empty($booking['arrival_method']) || !empty($booking['arrival_verified_at'])) {
                throw new Exception('A recorded arrival prevents filing a worker no-show complaint.');
            }

            $pendingArrivalStmt = $this->pdo->prepare("
                SELECT COUNT(*) FROM booking_arrival_requests
                WHERE booking_id=? AND status='pending'
            ");
            $pendingArrivalStmt->execute([$bookingId]);
            if ((int)$pendingArrivalStmt->fetchColumn() > 0) {
                throw new Exception('A pending manual-arrival request prevents filing a worker no-show complaint until it is reviewed.');
            }
            if (self::hasRecentLocationNearBooking($this->pdo, $booking)) {
                throw new Exception('Recent worker location activity near the booking address prevents filing a worker no-show complaint.');
            }

            $scheduledAt = strtotime((string)$booking['scheduled_at']);
            $deadlineStmt = $this->pdo->prepare('SELECT ? <= DATE_SUB(NOW(), INTERVAL 30 MINUTE)');
            $deadlineStmt->execute([$booking['scheduled_at']]);
            if (!$scheduledAt || !(bool)$deadlineStmt->fetchColumn()) {
                throw new Exception('Worker no-show complaints are available 30 minutes after the scheduled time.');
            }

            $existingStmt = $this->pdo->prepare("
                SELECT id FROM complaints
                WHERE booking_id=? AND complaint_type='worker_no_show'
                LIMIT 1
            ");
            $existingStmt->execute([$bookingId]);
            if ($existingStmt->fetchColumn()) {
                throw new Exception('A worker no-show complaint has already been filed for this booking.');
            }

            $reason = trim($subject) . ': ' . trim($description);
            $insert = $this->pdo->prepare("
                INSERT INTO complaints (
                    booking_id, complainant_id, against_id, subject, complaint_type,
                    description, status
                ) VALUES (?, ?, ?, ?, 'worker_no_show', ?, 'open')
            ");
            $insert->execute([
                $bookingId,
                $this->userId,
                (int)$booking['worker_id'],
                trim($subject),
                trim($description),
            ]);
            $complaintId = (int)$this->pdo->lastInsertId();

            $update = $this->pdo->prepare("
                UPDATE bookings
                SET status='cancelled', cancelled_by='customer',
                    proposed_time=NULL, proposal_expires_at=NULL,
                    pending_expires_at=NULL, travel_started_at=NULL,
                    travel_started_at_ms=NULL, updated_at=NOW()
                WHERE id=? AND status='accepted'
            ");
            $update->execute([$bookingId]);
            if ($update->rowCount() !== 1) {
                throw new Exception('This booking was already updated. Refresh and check its current status.');
            }
            $this->recordStatusHistory(
                $bookingId,
                self::STATUS_ACCEPTED,
                self::STATUS_CANCELLED,
                'Customer filed a worker no-show complaint. ' . $reason
            );
            $this->pdo->prepare("
                UPDATE booking_arrival_requests
                SET status='rejected', resolved_by=?, resolved_actor_role='customer',
                    resolution_reason='Booking cancelled after worker no-show complaint.',
                    resolved_at=NOW()
                WHERE booking_id=? AND status='pending'
            ")->execute([$this->userId, $bookingId]);

            $categoryStmt = $this->pdo->prepare('SELECT category_id FROM bookings WHERE id=?');
            $categoryStmt->execute([$bookingId]);
            $categoryId = (int)$categoryStmt->fetchColumn();
            $rebookUrl = defined('BASE_URL')
                ? BASE_URL . '/customer/book.php?category=' . $categoryId
                : '/customer/book.php?category=' . $categoryId;
            $this->notify(
                $this->userId,
                'Booking Cancelled After No-Show Report',
                'Your worker no-show report was filed for administrator review and the booking was cancelled. Filing is an allegation, not an upheld outcome. Rebook with another worker: ' . $rebookUrl,
                'booking',
                'booking:' . $bookingId . ':worker_no_show_rebook:' . $this->userId
            );
            $this->notify(
                (int)$booking['worker_id'],
                'Worker No-Show Complaint Filed',
                'The customer filed a worker no-show complaint for booking #' . $bookingId . '. The complaint is open for administrator review; no outcome has been decided.',
                'complaint',
                'booking:' . $bookingId . ':worker_no_show_filed:' . (int)$booking['worker_id']
            );
            return $complaintId;
        });
    }

    public static function hasRecentLocationNearBooking(PDO $pdo, array $booking): bool {
        if ($booking['lat'] === null || $booking['lng'] === null) {
            return false;
        }

        $stmt = $pdo->prepare("
            SELECT lat,lng,accuracy_m,fix_timestamp_ms
            FROM worker_locations
            WHERE worker_id=? AND updated_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            FOR UPDATE
        ");
        $stmt->execute([(int)$booking['worker_id']]);
        $location = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$location || $location['accuracy_m'] === null
            || (float)$location['accuracy_m'] <= 0
            || (float)$location['accuracy_m'] > (defined('MAX_ARRIVAL_ACCURACY_METERS') ? MAX_ARRIVAL_ACCURACY_METERS : 50.0)
            || $location['fix_timestamp_ms'] === null) {
            return false;
        }

        $nowMs = (int)floor(microtime(true) * 1000);
        $fixTimestampMs = (int)$location['fix_timestamp_ms'];
        if ($fixTimestampMs < $nowMs - 15 * 60 * 1000 || $fixTimestampMs > $nowMs) {
            return false;
        }

        $earthRadiusMeters = 6371000.0;
        $lat1 = deg2rad((float)$booking['lat']);
        $lat2 = deg2rad((float)$location['lat']);
        $latDelta = $lat2 - $lat1;
        $lngDelta = deg2rad((float)$location['lng'] - (float)$booking['lng']);
        $a = sin($latDelta / 2) ** 2
            + cos($lat1) * cos($lat2) * sin($lngDelta / 2) ** 2;
        $distanceMeters = $earthRadiusMeters * 2 * atan2(sqrt($a), sqrt(1 - $a));
        $arrivalRadiusMeters = defined('SHARED_GEOFENCE_RADIUS_METERS') ? (float)SHARED_GEOFENCE_RADIUS_METERS : 100.0;

        return $distanceMeters <= $arrivalRadiusMeters;
    }

    public function reschedule(array $booking, string $proposedTime): string {
        return $this->atomically(function () use ($booking, $proposedTime): string {
            // 1. Worker lock FOR UPDATE
            $wLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ? FOR UPDATE');
            $wLock->execute([(int)$booking['worker_id']]);

            // 2. Booking lock FOR UPDATE
            $bLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bLock->execute([(int)$booking['id']]);
            $currentBooking = $bLock->fetch();
            if (!$currentBooking || $currentBooking['status'] !== 'pending') {
                throw new Exception("Only pending bookings can be rescheduled.");
            }

            if (AppointmentValidator::isPendingRequestExpired($currentBooking)) {
                throw new Exception("This booking request has expired and cannot be rescheduled.");
            }

            // Validate proposed time with shared validator
            $validator = new AppointmentValidator($this->pdo);
            $res = $validator->validateAppointment((int)$currentBooking['worker_id'], $proposedTime, [
                'exclude_booking_id' => (int)$currentBooking['id'],
                'customer_id'        => (int)$currentBooking['customer_id'],
                'category_id'        => (int)$currentBooking['category_id'],
                'lat'                => $currentBooking['lat'] !== null ? (float)$currentBooking['lat'] : null,
                'lng'                => $currentBooking['lng'] !== null ? (float)$currentBooking['lng'] : null,
                'is_reschedule'      => true,
            ]);
            if (!$res['valid']) {
                throw new Exception("Cannot propose this time: " . $res['reason']);
            }

            $maxProposalSec = (defined('BOOKING_PROPOSAL_EXPIRY_HOURS') ? BOOKING_PROPOSAL_EXPIRY_HOURS : 24) * 3600;
            $proposalExpiryTs = min(time() + $maxProposalSec, strtotime($currentBooking['scheduled_at']));
            if ($proposalExpiryTs <= time()) {
                throw new Exception("The original appointment time has passed; no reschedule proposal can be opened.");
            }
            $proposalExpiresAt = date('Y-m-d H:i:s', $proposalExpiryTs);

            // The original slot remains reserved. The proposal is tentative until accepted.
            $stmt = $this->pdo->prepare("UPDATE bookings SET proposed_time=?, proposal_expires_at=?, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?");
            $stmt->execute([$proposedTime, $proposalExpiresAt, $currentBooking['id']]);

            $newStatus = 'reschedule_requested';
            $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status'], 'Worker proposed ' . date('Y-m-d H:i:s', strtotime($proposedTime)));
            $this->notify(
                (int)$currentBooking['customer_id'],
                'Reschedule Requested',
                'The worker proposed a tentative time: ' . date('M d, g:i A', strtotime($proposedTime)) . '. Availability will be checked when you accept. Your original appointment remains reserved until then.',
                'booking',
                'booking:' . $currentBooking['id'] . ':reschedule_requested:' . $currentBooking['customer_id']
            );
            return $newStatus;
        });
    }

    public function acceptReschedule(array $booking): string {
        return $this->atomically(function () use ($booking): string {
            // 1. Worker lock FOR UPDATE
            $wLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id = ? FOR UPDATE');
            $wLock->execute([(int)$booking['worker_id']]);

            // 2. Booking lock FOR UPDATE
            $bLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bLock->execute([(int)$booking['id']]);
            $currentBooking = $bLock->fetch();
            if (!$currentBooking || $currentBooking['status'] !== 'reschedule_requested') {
                throw new Exception("No reschedule request to accept.");
            }

            if (empty($currentBooking['proposed_time'])) {
                throw new Exception("No proposed time found for this booking.");
            }

            // The proposal may not outlive the original appointment.
            $proposalUpdatedTs = strtotime($currentBooking['updated_at']);
            $originalTs = strtotime($currentBooking['scheduled_at']);
            $maxProposalSec = (defined('BOOKING_PROPOSAL_EXPIRY_HOURS') ? BOOKING_PROPOSAL_EXPIRY_HOURS : 24) * 3600;
            $proposalExpiry = !empty($currentBooking['proposal_expires_at'])
                ? strtotime($currentBooking['proposal_expires_at'])
                : min($proposalUpdatedTs + $maxProposalSec, $originalTs);

            if (time() >= $proposalExpiry) {
                $expiredStatus = $originalTs <= time() ? self::STATUS_OVERDUE : self::STATUS_PENDING;
                $pendingExpiresAt = $expiredStatus === self::STATUS_PENDING
                    ? date('Y-m-d H:i:s', min(time() + (defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24) * 3600, $originalTs))
                    : null;
                $stmt = $this->pdo->prepare("UPDATE bookings SET proposed_time=NULL, proposal_expires_at=NULL, pending_expires_at=?, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?");
                $stmt->execute([$pendingExpiresAt, $currentBooking['id']]);
                $this->updateStatus($currentBooking['id'], $expiredStatus, self::STATUS_RESCHEDULE_REQUESTED, 'Reschedule proposal expired; original appointment retained.');
                $message = $expiredStatus === self::STATUS_OVERDUE
                    ? 'The proposal expired at or after the original appointment time. The booking remains on record for explicit follow-up.'
                    : 'The proposal expired. Your original appointment remains reserved; ask the worker for another proposal.';
                $this->notify((int)$currentBooking['customer_id'], 'Reschedule Proposal Expired', $message, 'booking', 'booking:' . $currentBooking['id'] . ':proposal_expired:' . $currentBooking['customer_id']);
                $this->notify((int)$currentBooking['worker_id'], 'Reschedule Proposal Expired', $message, 'booking', 'booking:' . $currentBooking['id'] . ':proposal_expired:' . $currentBooking['worker_id']);
                return 'proposal_expired';
            }

            // Revalidate proposed time under lock
            $validator = new AppointmentValidator($this->pdo);
            $res = $validator->validateAppointment((int)$currentBooking['worker_id'], $currentBooking['proposed_time'], [
                'exclude_booking_id' => (int)$currentBooking['id'],
                'customer_id'        => (int)$currentBooking['customer_id'],
                'category_id'        => (int)$currentBooking['category_id'],
                'lat'                => $currentBooking['lat'] !== null ? (float)$currentBooking['lat'] : null,
                'lng'                => $currentBooking['lng'] !== null ? (float)$currentBooking['lng'] : null,
            ]);
            if (!$res['valid']) {
                throw new Exception("The proposed time slot is no longer available (" . $res['reason'] . "). The existing booking has not been changed.");
            }

            $newStatus = 'accepted';
            $stmt = $this->pdo->prepare("UPDATE bookings SET scheduled_at=proposed_time, proposed_time=NULL, proposal_expires_at=NULL, pending_expires_at=NULL, travel_started_at=NULL, travel_started_at_ms=NULL, arrival_method=NULL, arrival_verified_at=NULL, arrival_lat=NULL, arrival_lng=NULL, arrival_accuracy_m=NULL, arrival_distance_m=NULL, updated_at=NOW() WHERE id=?");
            $stmt->execute([$currentBooking['id']]);

            $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status'], 'Customer accepted reschedule proposal to ' . $currentBooking['proposed_time']);
            $this->notify((int)$currentBooking['worker_id'], 'Reschedule Accepted', 'The customer accepted your proposed time. Your schedule has been updated.', 'booking', 'booking:' . $currentBooking['id'] . ':reschedule_accepted:' . $currentBooking['worker_id']);
            return $newStatus;
        });
    }

    public function rejectReschedule(array $booking): string {
        return $this->atomically(function () use ($booking): string {
            $bLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id = ? FOR UPDATE');
            $bLock->execute([(int)$booking['id']]);
            $currentBooking = $bLock->fetch();
            if (!$currentBooking || $currentBooking['status'] !== 'reschedule_requested') {
                throw new Exception("No reschedule request to reject.");
            }

            $newStatus = strtotime($currentBooking['scheduled_at']) <= time()
                ? self::STATUS_OVERDUE
                : self::STATUS_PENDING;
            $pendingExpiresAt = $newStatus === self::STATUS_PENDING
                ? date('Y-m-d H:i:s', min(time() + (defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24) * 3600, strtotime($currentBooking['scheduled_at'])))
                : null;
            $stmt = $this->pdo->prepare("UPDATE bookings SET proposed_time=NULL, proposal_expires_at=NULL, pending_expires_at=?, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?");
            $stmt->execute([$pendingExpiresAt, $currentBooking['id']]);
            $reason = $newStatus === self::STATUS_OVERDUE
                ? 'Customer rejected proposal after original appointment time; booking retained for explicit review.'
                : 'Customer rejected proposed time; original appointment retained.';
            $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status'], $reason);
            $notice = $newStatus === self::STATUS_OVERDUE
                ? 'The proposal was rejected after the original appointment time. The booking remains on record for explicit follow-up.'
                : 'The customer rejected the proposed time. The original appointment remains reserved; another proposal may be made.';
            $this->notify((int)$currentBooking['worker_id'], 'Reschedule Rejected', $notice, 'booking', 'booking:' . $currentBooking['id'] . ':reschedule_rejected:' . $currentBooking['worker_id']);
            $this->notify((int)$currentBooking['customer_id'], 'Reschedule Rejected', $notice, 'booking', 'booking:' . $currentBooking['id'] . ':reschedule_rejected_customer:' . $currentBooking['customer_id']);
            return $newStatus;
        });
    }

    private function lockBookingForUpdate(int $bookingId): ?array {
        $workerLookup = $this->pdo->prepare('SELECT worker_id FROM bookings WHERE id=?');
        $workerLookup->execute([$bookingId]);
        $workerId = (int)$workerLookup->fetchColumn();
        if ($workerId <= 0) {
            return null;
        }
        $workerLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
        $workerLock->execute([$workerId]);
        if (!$workerLock->fetchColumn()) {
            return null;
        }
        $bookingLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
        $bookingLock->execute([$bookingId]);
        return $bookingLock->fetch() ?: null;
    }

    /**
     * Automated Expiry Task for pending requests and reschedule proposals.
     * Fully safe and idempotent for repeated cron/maintenance executions.
     */
    public function expireStaleBookings(): array {
        $expiredPending = 0;
        $expiredProposals = 0;
        $maxPendingHours = defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24;
        $maxProposalHours = defined('BOOKING_PROPOSAL_EXPIRY_HOURS') ? BOOKING_PROPOSAL_EXPIRY_HOURS : 24;

        $pendingQuery = $this->pdo->prepare("
            SELECT id FROM bookings
            WHERE status='pending'
              AND (
                (pending_expires_at IS NOT NULL AND NOW() >= pending_expires_at)
                OR (pending_expires_at IS NULL AND (NOW() >= DATE_ADD(created_at, INTERVAL ? HOUR) OR NOW() >= scheduled_at))
              )
        ");
        $pendingQuery->execute([$maxPendingHours]);
        foreach ($pendingQuery->fetchAll(PDO::FETCH_COLUMN) as $bookingId) {
            $expired = $this->atomically(function () use ($bookingId) {
                $booking = $this->lockBookingForUpdate((int)$bookingId);
                if (!$booking || $booking['status'] !== self::STATUS_PENDING
                    || !AppointmentValidator::isPendingRequestExpired($booking)) {
                    return false;
                }
                $this->updateStatus((int)$booking['id'], self::STATUS_CANCELLED, self::STATUS_PENDING, 'Booking request expired without worker response.');
                foreach ([(int)$booking['customer_id'], (int)$booking['worker_id']] as $recipientId) {
                    $this->notify($recipientId, 'Booking Request Expired', 'A booking request expired because it was not accepted within the confirmation window.', 'booking', "booking:{$booking['id']}:expired:{$recipientId}");
                }
                return true;
            });
            $expiredPending += $expired ? 1 : 0;
        }

        $proposalQuery = $this->pdo->prepare("
            SELECT id FROM bookings
            WHERE status='reschedule_requested'
              AND (
                (proposal_expires_at IS NOT NULL AND NOW() >= proposal_expires_at)
                OR (proposal_expires_at IS NULL AND (NOW() >= DATE_ADD(updated_at, INTERVAL ? HOUR) OR NOW() >= scheduled_at))
              )
        ");
        $proposalQuery->execute([$maxProposalHours]);
        foreach ($proposalQuery->fetchAll(PDO::FETCH_COLUMN) as $bookingId) {
            $expired = $this->atomically(function () use ($bookingId, $maxProposalHours) {
                $booking = $this->lockBookingForUpdate((int)$bookingId);
                if (!$booking || $booking['status'] !== self::STATUS_RESCHEDULE_REQUESTED) {
                    return false;
                }
                $fallbackDeadline = min(
                    strtotime($booking['updated_at']) + $maxProposalHours * 3600,
                    strtotime($booking['scheduled_at'])
                );
                $deadline = !empty($booking['proposal_expires_at'])
                    ? strtotime($booking['proposal_expires_at'])
                    : $fallbackDeadline;
                if (time() < $deadline) {
                    return false;
                }

                $newStatus = strtotime($booking['scheduled_at']) <= time()
                    ? self::STATUS_OVERDUE
                    : self::STATUS_PENDING;
                $pendingExpiresAt = $newStatus === self::STATUS_PENDING
                    ? date('Y-m-d H:i:s', min(time() + (defined('BOOKING_REQUEST_EXPIRY_HOURS') ? BOOKING_REQUEST_EXPIRY_HOURS : 24) * 3600, strtotime($booking['scheduled_at'])))
                    : null;
                $stmt = $this->pdo->prepare('UPDATE bookings SET proposed_time=NULL, proposal_expires_at=NULL, pending_expires_at=?, travel_started_at=NULL, travel_started_at_ms=NULL, updated_at=NOW() WHERE id=?');
                $stmt->execute([$pendingExpiresAt, (int)$booking['id']]);
                $reason = $newStatus === self::STATUS_OVERDUE
                    ? 'Reschedule deadline reached at the original appointment time; booking retained for explicit follow-up.'
                    : 'Reschedule proposal expired; original appointment retained.';
                $this->updateStatus((int)$booking['id'], $newStatus, self::STATUS_RESCHEDULE_REQUESTED, $reason);
                $notice = $newStatus === self::STATUS_OVERDUE
                    ? 'The proposal expired at or after the original appointment time. The booking remains on record for explicit follow-up.'
                    : 'The proposal expired. The original appointment remains reserved; another proposal may be requested.';
                foreach ([(int)$booking['customer_id'], (int)$booking['worker_id']] as $recipientId) {
                    $this->notify($recipientId, 'Reschedule Proposal Expired', $notice, 'booking', "booking:{$booking['id']}:proposal_expired:{$recipientId}");
                }
                return true;
            });
            $expiredProposals += $expired ? 1 : 0;
        }

        return [
            'expired_pending'   => $expiredPending,
            'expired_proposals' => $expiredProposals,
            'total'             => $expiredPending + $expiredProposals,
        ];
    }

    public function startTravel(int $bookingId): string {
        return $this->atomically(function () use ($bookingId): string {
            $workerLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
            $workerLock->execute([$this->userId]);
            if (!$workerLock->fetchColumn()) {
                throw new Exception('Worker profile not found.');
            }
            $stmt = $this->pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
            $stmt->execute([$bookingId]);
            $booking = $stmt->fetch();
            if (!$booking || (int)$booking['worker_id'] !== $this->userId) {
                throw new Exception('This is not your booking.');
            }
            if ($booking['status'] !== self::STATUS_ACCEPTED || !empty($booking['travel_started_at'])) {
                throw new Exception('Travel can only be started once for an accepted booking that has not arrived.');
            }
            if ($booking['proposed_time'] !== null) {
                throw new Exception('Travel cannot start while a reschedule proposal is open.');
            }
            $startedAtMs = (int)round(microtime(true) * 1000);
            $this->pdo->prepare('UPDATE bookings SET travel_started_at=NOW(3), travel_started_at_ms=?, updated_at=NOW() WHERE id=? AND status=?')
                ->execute([$startedAtMs, $bookingId, self::STATUS_ACCEPTED]);
            $history = $this->pdo->prepare('INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)');
            $history->execute([$bookingId, self::STATUS_ACCEPTED, self::STATUS_ACCEPTED, $this->userId, $this->role, 'Worker explicitly started travelling; customer tracking enabled.']);
            $this->notify((int)$booking['customer_id'], 'Worker En Route', 'Your worker started travelling to your appointment. Booking-specific live tracking is now available.', 'booking', 'booking:' . $bookingId . ':travel_started:' . $booking['customer_id']);
            return 'en_route';
        });
    }

    public function arrived(array $booking): string {
        return $this->atomically(function () use ($booking): string {
            if ($this->role !== 'worker') {
                throw new Exception('Only the assigned worker may report arrival.');
            }
            $workerLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
            $workerLock->execute([$this->userId]);
            if (!$workerLock->fetchColumn()) {
                throw new Exception('Worker profile not found.');
            }
            $stmt = $this->pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
            $stmt->execute([(int)$booking['id']]);
            $currentBooking = $stmt->fetch();
            if (!$currentBooking || (int)$currentBooking['worker_id'] !== $this->userId) {
                throw new Exception('This is not your booking.');
            }
            if ($currentBooking['status'] !== self::STATUS_ACCEPTED || empty($currentBooking['travel_started_at']) || !empty($currentBooking['proposed_time'])) {
                throw new Exception('Arrival can only be reported for an accepted booking with active travel.');
            }
            $update = $this->pdo->prepare("UPDATE bookings SET status='arrived', arrival_method='manual', arrival_verified_at=NOW(), arrival_lat=NULL, arrival_lng=NULL, arrival_accuracy_m=NULL, arrival_distance_m=NULL, updated_at=NOW() WHERE id=? AND status='accepted'");
            $update->execute([(int)$currentBooking['id']]);
            if ($update->rowCount() !== 1) {
                throw new Exception('This booking was already updated. Refresh and check its current status.');
            }
            $bookingId = (int)$currentBooking['id'];
            $customerId = (int)$currentBooking['customer_id'];
            $this->recordStatusHistory($bookingId, self::STATUS_ACCEPTED, self::STATUS_ARRIVED, 'Worker manually reported arrival; this was not GPS-verified.');
            $this->closePendingArrivalRequests($bookingId, 'Worker reported arrival; no GPS verification was used.');
            $this->notify($customerId, 'Worker Reported Arrival', 'The worker marked themselves as arrived. This was not GPS-verified.', 'arrival', 'booking:' . $bookingId . ':worker_reported_arrival:' . $customerId);
            return self::STATUS_ARRIVED;
        });
    }

    public function requestManualArrival(int $bookingId, string $reason, string $gpsFailureDetails): string {
        return $this->atomically(function () use ($bookingId, $reason, $gpsFailureDetails): string {
            $workerLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
            $workerLock->execute([$this->userId]);
            if (!$workerLock->fetchColumn()) {
                throw new Exception('Worker profile not found.');
            }
            $stmt = $this->pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
            $stmt->execute([$bookingId]);
            $booking = $stmt->fetch();
            if (!$booking || (int)$booking['worker_id'] !== $this->userId) {
                throw new Exception('This is not your booking.');
            }
            if ($booking['status'] !== self::STATUS_ACCEPTED || empty($booking['travel_started_at']) || !empty($booking['proposed_time'])) {
                throw new Exception('A manual arrival request requires an accepted booking with an active travel event.');
            }
            $reason = trim($reason);
            $gpsFailureDetails = trim($gpsFailureDetails);
            if (mb_strlen($reason) < 10 || mb_strlen($gpsFailureDetails) < 5) {
                throw new InvalidArgumentException('Explain why manual arrival is needed and describe the GPS failure.');
            }
            $pending = $this->pdo->prepare("SELECT id FROM booking_arrival_requests WHERE booking_id=? AND status='pending' LIMIT 1 FOR UPDATE");
            $pending->execute([$bookingId]);
            if ($pending->fetchColumn()) {
                throw new Exception('A manual arrival request is already awaiting a decision.');
            }
            $this->pdo->prepare("INSERT INTO booking_arrival_requests (booking_id,worker_id,reason,gps_failure_details) VALUES (?,?,?,?)")
                ->execute([$bookingId, $this->userId, $reason, $gpsFailureDetails]);
            $this->notify((int)$booking['customer_id'], 'Manual Arrival Confirmation Requested', 'The worker reported a GPS problem and requested manual arrival confirmation. Review the reason in your booking tracking page.', 'booking', 'booking:' . $bookingId . ':manual_arrival_requested:' . $booking['customer_id']);
            return 'manual_arrival_pending';
        });
    }

    public function resolveManualArrival(int $bookingId, int $requestId, bool $approve, string $resolutionReason = '', string $independentEvidence = ''): string {
        return $this->atomically(function () use ($bookingId, $requestId, $approve, $resolutionReason, $independentEvidence): string {
            $lookup = $this->pdo->prepare('SELECT worker_id FROM bookings WHERE id=?');
            $lookup->execute([$bookingId]);
            $workerId = (int)$lookup->fetchColumn();
            if ($workerId <= 0) {
                throw new Exception('Booking not found.');
            }
            $workerLock = $this->pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
            $workerLock->execute([$workerId]);
            if (!$workerLock->fetchColumn()) {
                throw new Exception('Worker profile not found.');
            }
            $bookingLock = $this->pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
            $bookingLock->execute([$bookingId]);
            $booking = $bookingLock->fetch();
            if (!$booking || (int)$booking['worker_id'] !== $workerId) {
                throw new Exception('Booking assignment changed; refresh and retry.');
            }
            $isCustomer = $this->role === 'customer' && (int)$booking['customer_id'] === $this->userId;
            $isAdmin = $this->role === 'admin' || (defined('ROLE_ADMIN') && $this->role === ROLE_ADMIN);
            if (!$isCustomer && !$isAdmin) {
                throw new Exception('Only the booking customer or an administrator may resolve this request.');
            }
            if ($approve && $isAdmin && (mb_strlen(trim($resolutionReason)) < 10 || mb_strlen(trim($independentEvidence)) < 10)) {
                throw new InvalidArgumentException('Administrator approval requires why customer confirmation was unavailable and independent supporting evidence.');
            }
            $requestStmt = $this->pdo->prepare("SELECT * FROM booking_arrival_requests WHERE id=? AND booking_id=? AND worker_id=? AND status='pending' FOR UPDATE");
            $requestStmt->execute([$requestId, $bookingId, $workerId]);
            $request = $requestStmt->fetch();
            if (!$request) {
                throw new Exception('Manual arrival request is no longer pending.');
            }
            if ($booking['status'] !== self::STATUS_ACCEPTED || empty($booking['travel_started_at']) || !empty($booking['proposed_time'])) {
                throw new Exception('Manual arrival can only be resolved for an accepted booking with active travel.');
            }
            $newRequestStatus = $approve ? 'approved' : 'rejected';
            $reason = trim($resolutionReason);
            if ($approve && $isCustomer && $reason === '') {
                $reason = 'Customer confirmed the worker had arrived.';
            }
            $this->pdo->prepare('UPDATE booking_arrival_requests SET status=?, resolved_by=?, resolved_actor_role=?, resolution_reason=?, independent_evidence=?, resolved_at=NOW() WHERE id=? AND status=?')
                ->execute([$newRequestStatus, $this->userId, $isAdmin ? 'admin' : 'customer', $reason, $isAdmin ? trim($independentEvidence) : null, $requestId, 'pending']);

            if (!$approve) {
                $this->notify($workerId, 'Manual Arrival Not Confirmed', 'The customer did not confirm manual arrival. The booking remains accepted; use GPS arrival or contact support.', 'booking', 'booking:' . $bookingId . ':manual_arrival_rejected:' . $requestId);
                return 'manual_arrival_rejected';
            }

            $update = $this->pdo->prepare("UPDATE bookings SET status='arrived', arrival_method='manual', arrival_verified_at=NOW(), arrival_lat=NULL, arrival_lng=NULL, arrival_accuracy_m=NULL, arrival_distance_m=NULL, updated_at=NOW() WHERE id=? AND status='accepted'");
            $update->execute([$bookingId]);
            if ($update->rowCount() !== 1) {
                throw new Exception('This booking was already updated. Refresh and check its current status.');
            }
            $actorLabel = $isAdmin ? 'Administrator' : 'Customer';
            $this->recordStatusHistory($bookingId, self::STATUS_ACCEPTED, self::STATUS_ARRIVED, 'Manually confirmed arrival by ' . strtolower($actorLabel) . '; not GPS-verified.');
            $this->notify((int)$booking['customer_id'], 'Manually Confirmed Arrival', 'Arrival was manually confirmed. This was not GPS-verified; live travel tracking has ended.', 'arrival', 'booking:' . $bookingId . ':manual_arrived:' . $booking['customer_id']);
            $this->notify($workerId, 'Manual Arrival Approved', 'Your manual arrival request was approved. The booking is marked as manually confirmed, not GPS-verified.', 'arrival', 'booking:' . $bookingId . ':manual_arrived:' . $workerId);
            return self::STATUS_ARRIVED;
        });
    }

    private function recordStatusHistory(int $bookingId, string $from, string $to, string $reason): void {
        $stmt = $this->pdo->prepare('INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$bookingId, $from, $to, $this->userId, $this->role, $reason]);
    }

    private function closePendingArrivalRequests(int $bookingId, string $reason): void {
        $stmt = $this->pdo->prepare("UPDATE booking_arrival_requests SET status='rejected', resolved_by=?, resolved_actor_role='worker', resolution_reason=?, resolved_at=NOW() WHERE booking_id=? AND status='pending'");
        $stmt->execute([$this->userId, $reason, $bookingId]);
    }

    public function start(array $booking): string {
        return $this->atomically(function () use ($booking): string {
        $currentBooking = $this->lockBookingForUpdate((int)$booking['id']);
        if (!$currentBooking || $currentBooking['status'] !== self::STATUS_ARRIVED) {
            throw new Exception("Cannot start. Worker has not arrived.");
        }
        
        $newStatus = 'in_progress';
        $stmt = $this->pdo->prepare('UPDATE bookings SET started_at=NOW() WHERE id=? AND status=?');
        $stmt->execute([$currentBooking['id'], self::STATUS_ARRIVED]);
        
        $this->updateStatus($currentBooking['id'], $newStatus, $currentBooking['status']);
        $this->notify($currentBooking['customer_id'], 'Service In Progress', 'Your worker has started the job. You will be notified when it is completed.', 'booking', 'booking:' . $currentBooking['id'] . ':in_progress:' . $currentBooking['customer_id']);
        return $newStatus;
        });
    }

    public function complete(array $booking, ?array $proofImageFile = null): string {
        if ($this->role !== 'worker' && $this->role !== 'admin' && $this->role !== ROLE_ADMIN) {
            throw new Exception('Only the assigned worker or an administrator may complete this booking.');
        }

        $bookingId = (int)($booking['id'] ?? 0);
        if ($bookingId <= 0) {
            throw new Exception('Booking not found.');
        }

        $proofPath = null;
        try {
            return $this->atomically(function () use ($bookingId, $proofImageFile, &$proofPath): string {
            $currentBooking = $this->lockBookingForUpdate($bookingId);
            if (!$currentBooking) {
                throw new Exception('Booking not found.');
            }
            if ($this->role === 'worker' && (int)$currentBooking['worker_id'] !== $this->userId) {
                throw new Exception('This is not your booking.');
            }
            if ($currentBooking['status'] !== self::STATUS_IN_PROGRESS) {
                throw new Exception('Cannot complete booking. The job must be in progress before it can be marked as completed.');
            }

            $workerAccount = $this->pdo->prepare("SELECT is_active, is_verified, email_verified_at FROM users WHERE id=? AND role='worker'");
            $workerAccount->execute([(int)$currentBooking['worker_id']]);
            $worker = $workerAccount->fetch();
            if (!$worker || !(bool)$worker['is_active']) {
                throw new Exception('The assigned worker account is inactive.');
            }
            if ($this->role === 'worker' && (empty($worker['is_verified']) || empty($worker['email_verified_at']))) {
                throw new Exception('The worker account must be verified before completing bookings.');
            }

            $timeStmt = $this->pdo->prepare('SELECT started_at, NOW() AS server_now, TIMESTAMPDIFF(SECOND, started_at, NOW()) AS elapsed_seconds FROM bookings WHERE id=?');
            $timeStmt->execute([$bookingId]);
            $timeRow = $timeStmt->fetch();
            $startedAt = $timeRow['started_at'] ?? null;
            if (!$startedAt || strtotime((string)$startedAt) === false) {
                throw new Exception('A valid service start timestamp is required before completing this booking.');
            }
            if (strtotime((string)$timeRow['server_now']) === false || (int)$timeRow['elapsed_seconds'] < 0) {
                throw new Exception('The booking cannot be completed before the service start time.');
            }

            if (!$proofImageFile || !isset($proofImageFile['error']) || $proofImageFile['error'] === UPLOAD_ERR_NO_FILE) {
                throw new Exception('A photo of the completed work is required to mark this job as done. Please upload a proof image.');
            }
            $proofPath = handleSecureUpload($proofImageFile, 'proofs', ['image/jpeg', 'image/png', 'image/webp']);

            $stmt = $this->pdo->prepare('UPDATE bookings SET completed_at=NOW(), proof_image=? WHERE id=? AND status=? AND started_at IS NOT NULL AND started_at<=NOW()');
            $stmt->execute([$proofPath, $bookingId, self::STATUS_IN_PROGRESS]);
            if ($stmt->rowCount() !== 1) {
                throw new Exception('This booking was already updated or its start time is invalid. Refresh and review its current status.');
            }

            $stmt = $this->pdo->prepare('SELECT started_at, completed_at, TIMESTAMPDIFF(SECOND, started_at, completed_at) AS elapsed_seconds FROM bookings WHERE id=?');
            $stmt->execute([$bookingId]);
            $timeRow = $stmt->fetch();
            $started = strtotime((string)($timeRow['started_at'] ?? ''));
            $completed = strtotime((string)($timeRow['completed_at'] ?? ''));
            $elapsedSeconds = (int)($timeRow['elapsed_seconds'] ?? -1);
            if ($started === false || $completed === false || $elapsedSeconds < 0 || $completed < $started) {
                throw new Exception('Invalid completion timestamps; completion must not precede the actual service start.');
            }

            $rawHours = max(0.1, $elapsedSeconds / 3600);
            $overtimeThreshold = defined('OVERTIME_REVIEW_THRESHOLD_HOURS') ? (float)OVERTIME_REVIEW_THRESHOLD_HOURS : 12.0;
            $maxCap = defined('MAX_BILLABLE_HOURS_PER_JOB') ? (float)MAX_BILLABLE_HOURS_PER_JOB : 8.0;
            $hours = 1.0;
            $price = null;
            $requiresAdminReview = 0;

            if ($rawHours > $overtimeThreshold) {
                $requiresAdminReview = 1;
                $hours = $maxCap;
            } else {
                $hours = min($maxCap, max(1.0, ceil($rawHours * 2) / 2));
                $rateStmt = $this->pdo->prepare('SELECT hourly_rate FROM worker_profiles WHERE user_id=?');
                $rateStmt->execute([(int)$currentBooking['worker_id']]);
                $workerProfile = $rateStmt->fetch();
                $price = (float)($workerProfile['hourly_rate'] ?? 0) * $hours;
            }

            $stmt = $this->pdo->prepare('UPDATE bookings SET total_price=?, duration_hours=?, requires_admin_review=? WHERE id=? AND status=?');
            $stmt->execute([$price, $price !== null ? $hours : null, $requiresAdminReview, $bookingId, self::STATUS_IN_PROGRESS]);

            if ($price !== null && !$requiresAdminReview) {
                $wpUpdate = $this->pdo->prepare('UPDATE worker_profiles SET total_jobs = total_jobs + 1, total_earnings = total_earnings + ? WHERE user_id = ?');
                $wpUpdate->execute([$price, (int)$currentBooking['worker_id']]);
            }

            $this->updateStatus($bookingId, self::STATUS_COMPLETED, $currentBooking['status']);

            if ($requiresAdminReview) {
                $this->notify((int)$currentBooking['customer_id'], 'Job Completed — Billing Flagged for Review', 'Your job is complete. Because the active duration exceeded 12 hours, the final bill has been flagged for administrator confirmation rather than automatic charging.', 'booking', 'booking:' . $bookingId . ':review:' . $currentBooking['customer_id']);
                $this->notify((int)$currentBooking['worker_id'], 'Job Completed — Overtime Flagged for Review', 'Job marked complete. Duration exceeded 12 hours and has been flagged for administrator confirmation.', 'booking', 'booking:' . $bookingId . ':review:' . $currentBooking['worker_id']);
            } else {
                $this->notify((int)$currentBooking['customer_id'], 'Job Completed', 'Your job is complete. Review the completed booking and leave feedback for your worker in Booking History.', 'review', 'booking:' . $bookingId . ':completed:' . $currentBooking['customer_id']);
            }
                return self::STATUS_COMPLETED;
            });
        } catch (Throwable $exception) {
            if ($proofPath && is_file(__DIR__ . '/../../' . $proofPath)) {
                unlink(__DIR__ . '/../../' . $proofPath);
            }
            throw $exception;
        }
    }
}
