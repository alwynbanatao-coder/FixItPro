<?php
require_once __DIR__.'/../booking_model.php';
require_once __DIR__.'/SpecificQuoteSettlementService.php';
/**
 * FixItPro — Cash-on-Completion Payment Acknowledgment Service
 *
 * Manages worker-reported cash receipts and customer confirmations/discrepancies
 * separately from booking completion status and historical price fields.
 */

require_once __DIR__ . '/../numeric_validation.php';
require_once __DIR__ . '/../upload_helper.php';

class PaymentAcknowledgmentException extends DomainException
{
    private int $httpStatus;

    public function __construct(string $message, int $httpStatus = 409)
    {
        parent::__construct($message, $httpStatus);
        $this->httpStatus = $httpStatus;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}

class PaymentAcknowledgmentService
{
    public const STATUS_NOT_RECEIVED = 'not_received';
    public const STATUS_PENDING_CUSTOMER = 'pending_customer';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_DISPUTED = 'disputed';

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Check whether the payment acknowledgment tables exist in the active database.
     */
    public static function installed(PDO $pdo): bool
    {
        $stmt = $pdo->query("
            SELECT COUNT(*)
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('booking_payment_acknowledgments', 'booking_payment_events')
        ");
        return (int)$stmt->fetchColumn() === 2;
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            self::STATUS_NOT_RECEIVED => 'Not Yet Received',
            self::STATUS_PENDING_CUSTOMER => 'Awaiting Customer Confirmation',
            self::STATUS_CONFIRMED => 'Mutually Acknowledged',
            self::STATUS_DISPUTED => 'Disputed',
            default => 'Not Recorded',
        };
    }

    /**
     * Worker records or updates the actual cash amount received for a completed booking.
     */
    public function recordCash(int $bookingId, int $workerId, mixed $rawAmount, mixed $rawNote = ''): array
    {
        if (!is_string($rawNote)) {
            throw new InvalidArgumentException('Payment note must be text.');
        }
        $note = trim($rawNote);
        if (mb_strlen($note) > 500) {
            throw new InvalidArgumentException('Payment note cannot exceed 500 characters.');
        }

        $amount = validatedDecimal($rawAmount, 'Cash received', 0.01, 99999999.99, 2);
        $amountStr = number_format($amount, 2, '.', '');
        $formattedAmount = number_format($amount, 2);

        $this->requireAuthorizedWorker($workerId);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $booking = $this->lockBooking($bookingId);
            if ((int)$booking['worker_id'] !== $workerId) {
                throw new PaymentAcknowledgmentException('You are not authorized to record cash payment for this booking.', 403);
            }
            $this->assertPaymentEligible($booking);

            $existing = $this->lockPaymentByBooking($bookingId);
            if ($existing) {
                if ($existing['status'] === self::STATUS_CONFIRMED) {
                    throw new PaymentAcknowledgmentException('This cash payment has been confirmed by the customer and is locked.', 409);
                }
                if ($existing['status'] === self::STATUS_DISPUTED) {
                    throw new PaymentAcknowledgmentException('This cash payment is under discrepancy review and cannot be modified.', 409);
                }

                $sameAmount = $existing['reported_amount'] !== null && number_format((float)$existing['reported_amount'], 2, '.', '') === $amountStr;
                $sameNote = (string)($existing['worker_note'] ?? '') === $note;
                if ($existing['status'] === self::STATUS_PENDING_CUSTOMER && $sameAmount && $sameNote) {
                    throw new PaymentAcknowledgmentException('This exact cash report is already awaiting customer confirmation.', 409);
                }

                $paymentId = (int)$existing['id'];
                $prevStatus = (string)$existing['status'];
                $prevAmount = $existing['reported_amount'] !== null ? (string)$existing['reported_amount'] : null;
                $newVersion = (int)$existing['version'] + 1;
                $eventType = ($prevStatus === self::STATUS_PENDING_CUSTOMER) ? 'updated_cash' : 'recorded_cash';

                $updateStmt = $this->pdo->prepare("
                    UPDATE booking_payment_acknowledgments
                    SET status = 'pending_customer',
                        reported_amount = ?,
                        confirmed_amount = NULL,
                        worker_note = ?,
                        version = ?,
                        worker_submitted_at = NOW(3),
                        customer_responded_at = NULL
                    WHERE id = ?
                      AND version = ?
                      AND status IN ('not_received', 'pending_customer')
                ");
                $updateStmt->execute([
                    $amountStr,
                    $note !== '' ? $note : null,
                    $newVersion,
                    $paymentId,
                    (int)$existing['version'],
                ]);
                if ($updateStmt->rowCount() !== 1) {
                    throw new PaymentAcknowledgmentException('Payment record changed concurrently. Refresh and retry.', 409);
                }
            } else {
                $prevStatus = null;
                $prevAmount = null;
                $newVersion = 1;
                $eventType = 'recorded_cash';

                $insertStmt = $this->pdo->prepare("
                    INSERT INTO booking_payment_acknowledgments (
                        booking_id, worker_id, customer_id, status,
                        reported_amount, confirmed_amount, worker_note,
                        version, worker_submitted_at, customer_responded_at
                    ) VALUES (?, ?, ?, 'pending_customer', ?, NULL, ?, 1, NOW(3), NULL)
                ");
                $insertStmt->execute([
                    $bookingId,
                    $workerId,
                    (int)$booking['customer_id'],
                    $amountStr,
                    $note !== '' ? $note : null,
                ]);
                $paymentId = (int)$this->pdo->lastInsertId();
            }

            $this->recordEvent(
                $paymentId,
                $bookingId,
                $workerId,
                'worker',
                $eventType,
                $prevStatus,
                self::STATUS_PENDING_CUSTOMER,
                $prevAmount,
                $amountStr,
                $newVersion,
                $note !== '' ? $note : null
            );

            $customerId = (int)$booking['customer_id'];
            $title = $eventType === 'updated_cash'
                ? "Updated Cash Payment Reported for Booking #{$bookingId}"
                : "Cash Payment Reported for Booking #{$bookingId}";
            $message = $eventType === 'updated_cash'
                ? "{$booking['worker_name']} updated the reported cash payment for {$booking['service_name']} (Booking #{$bookingId}) to ₱{$formattedAmount}. Please review the updated amount before confirming."
                : "{$booking['worker_name']} reported receiving ₱{$formattedAmount} in cash for {$booking['service_name']} (Booking #{$bookingId}). Open Booking History to confirm or report a discrepancy.";

            $this->sendNotification(
                $customerId,
                'payment',
                $title,
                $message,
                "booking:{$bookingId}:payment_reported:v{$newVersion}:{$customerId}"
            );

            if ($startedTx) {
                $this->pdo->commit();
            }
            return $this->getById($paymentId) ?? [];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Worker indicates cash payment has not yet been received for a completed booking.
     */
    public function markNotReceived(int $bookingId, int $workerId, mixed $rawNote = ''): array
    {
        if (!is_string($rawNote)) {
            throw new InvalidArgumentException('Payment note must be text.');
        }
        $note = trim($rawNote);
        if (mb_strlen($note) > 500) {
            throw new InvalidArgumentException('Payment note cannot exceed 500 characters.');
        }

        $this->requireAuthorizedWorker($workerId);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $booking = $this->lockBooking($bookingId);
            if ((int)$booking['worker_id'] !== $workerId) {
                throw new PaymentAcknowledgmentException('You are not authorized to update cash payment status for this booking.', 403);
            }
            $this->assertPaymentEligible($booking);

            $existing = $this->lockPaymentByBooking($bookingId);
            if ($existing) {
                if ($existing['status'] === self::STATUS_CONFIRMED) {
                    throw new PaymentAcknowledgmentException('This cash payment has been confirmed by the customer and is locked.', 409);
                }
                if ($existing['status'] === self::STATUS_DISPUTED) {
                    throw new PaymentAcknowledgmentException('This cash payment is under discrepancy review and cannot be modified.', 409);
                }
                if ($existing['status'] === self::STATUS_NOT_RECEIVED && (string)($existing['worker_note'] ?? '') === $note) {
                    throw new PaymentAcknowledgmentException('Payment is already marked as not yet received.', 409);
                }

                $paymentId = (int)$existing['id'];
                $prevStatus = (string)$existing['status'];
                $prevAmount = $existing['reported_amount'] !== null ? (string)$existing['reported_amount'] : null;
                $newVersion = (int)$existing['version'] + 1;

                $updateStmt = $this->pdo->prepare("
                    UPDATE booking_payment_acknowledgments
                    SET status = 'not_received',
                        reported_amount = NULL,
                        confirmed_amount = NULL,
                        worker_note = ?,
                        version = ?,
                        worker_submitted_at = NOW(3),
                        customer_responded_at = NULL
                    WHERE id = ?
                      AND version = ?
                      AND status IN ('not_received', 'pending_customer')
                ");
                $updateStmt->execute([
                    $note !== '' ? $note : null,
                    $newVersion,
                    $paymentId,
                    (int)$existing['version'],
                ]);
                if ($updateStmt->rowCount() !== 1) {
                    throw new PaymentAcknowledgmentException('Payment record changed concurrently. Refresh and retry.', 409);
                }
            } else {
                $prevStatus = null;
                $prevAmount = null;
                $newVersion = 1;

                $insertStmt = $this->pdo->prepare("
                    INSERT INTO booking_payment_acknowledgments (
                        booking_id, worker_id, customer_id, status,
                        reported_amount, confirmed_amount, worker_note,
                        version, worker_submitted_at, customer_responded_at
                    ) VALUES (?, ?, ?, 'not_received', NULL, NULL, ?, 1, NOW(3), NULL)
                ");
                $insertStmt->execute([
                    $bookingId,
                    $workerId,
                    (int)$booking['customer_id'],
                    $note !== '' ? $note : null,
                ]);
                $paymentId = (int)$this->pdo->lastInsertId();
            }

            $this->recordEvent(
                $paymentId,
                $bookingId,
                $workerId,
                'worker',
                'marked_not_received',
                $prevStatus,
                self::STATUS_NOT_RECEIVED,
                $prevAmount,
                null,
                $newVersion,
                $note !== '' ? $note : null
            );

            if ($prevStatus === self::STATUS_PENDING_CUSTOMER) {
                $customerId = (int)$booking['customer_id'];
                $this->sendNotification(
                    $customerId,
                    'payment',
                    "Cash Payment Update for Booking #{$bookingId}",
                    "{$booking['worker_name']} updated Booking #{$bookingId} to cash payment not yet received.",
                    "booking:{$bookingId}:payment_unpaid:v{$newVersion}:{$customerId}"
                );
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
            return $this->getById($paymentId) ?? [];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Customer confirms the worker's latest reported cash amount and version.
     */
    public function confirmPayment(int $bookingId, int $customerId, mixed $expectedVersionRaw, mixed $expectedAmountRaw): array
    {
        $expectedVersion = validatedInteger($expectedVersionRaw, 'Payment record version', 1, 2147483647);
        $expectedAmount = validatedDecimal($expectedAmountRaw, 'Reported cash amount', 0.01, 99999999.99, 2);
        $expectedAmountStr = number_format($expectedAmount, 2, '.', '');

        $this->requireAuthorizedCustomer($customerId);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $booking = $this->lockBooking($bookingId);
            if ((int)$booking['customer_id'] !== $customerId) {
                throw new PaymentAcknowledgmentException('You are not authorized to confirm cash payment for this booking.', 403);
            }
            $this->assertPaymentEligible($booking);

            $row = $this->lockPaymentByBooking($bookingId);
            if (!$row) {
                throw new PaymentAcknowledgmentException('No cash payment report has been submitted for this booking yet.', 404);
            }
            if ($row['status'] === self::STATUS_CONFIRMED) {
                throw new PaymentAcknowledgmentException('This cash payment has already been confirmed.', 409);
            }
            if ($row['status'] === self::STATUS_DISPUTED) {
                throw new PaymentAcknowledgmentException('A discrepancy report is already open for this payment.', 409);
            }
            if ($row['status'] !== self::STATUS_PENDING_CUSTOMER) {
                throw new PaymentAcknowledgmentException('This booking is currently marked as payment not yet received.', 409);
            }

            if ((int)$row['version'] !== $expectedVersion
                || $row['reported_amount'] === null
                || number_format((float)$row['reported_amount'], 2, '.', '') !== $expectedAmountStr) {
                throw new PaymentAcknowledgmentException(
                    'The worker updated this reported cash amount. Please review the latest amount before confirming.',
                    409
                );
            }

            $updateStmt = $this->pdo->prepare("
                UPDATE booking_payment_acknowledgments
                SET status = 'confirmed',
                    confirmed_amount = reported_amount,
                    customer_responded_at = NOW(3)
                WHERE id = ?
                  AND status = 'pending_customer'
                  AND version = ?
                  AND reported_amount = ?
            ");
            $updateStmt->execute([(int)$row['id'], $expectedVersion, $expectedAmountStr]);
            if ($updateStmt->rowCount() !== 1) {
                throw new PaymentAcknowledgmentException('Unable to confirm because the payment record changed. Refresh and try again.', 409);
            }

            $this->recordEvent(
                (int)$row['id'],
                $bookingId,
                $customerId,
                'customer',
                'customer_confirmed',
                self::STATUS_PENDING_CUSTOMER,
                self::STATUS_CONFIRMED,
                $expectedAmountStr,
                $expectedAmountStr,
                $expectedVersion,
                'Customer confirmed reported cash amount.'
            );

            $workerId = (int)$booking['worker_id'];
            $formattedAmount = number_format($expectedAmount, 2);
            $this->sendNotification(
                $workerId,
                'payment',
                "Cash Payment Confirmed (Booking #{$bookingId})",
                "{$booking['customer_name']} confirmed receipt of ₱{$formattedAmount} in cash for {$booking['service_name']} (Booking #{$bookingId}).",
                "booking:{$bookingId}:payment_confirmed:v{$expectedVersion}:{$workerId}"
            );

            if ($startedTx) {
                $this->pdo->commit();
            }
            return $this->getById((int)$row['id']) ?? [];
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Customer reports a discrepancy on a pending reported cash amount via the existing complaint workflow.
     */
    public function reportDiscrepancy(
        int $bookingId,
        int $customerId,
        mixed $expectedVersionRaw,
        mixed $rawSubject,
        mixed $rawDescription,
        ?array $evidenceFile = null
    ): array {
        $expectedVersion = validatedInteger($expectedVersionRaw, 'Payment record version', 1, 2147483647);
        if (!is_string($rawSubject) || !is_string($rawDescription)) {
            throw new InvalidArgumentException('Discrepancy subject and explanation must be text.');
        }

        $subject = trim($rawSubject);
        $description = trim($rawDescription);
        if (mb_strlen($subject) < 3 || mb_strlen($subject) > 255) {
            throw new InvalidArgumentException('Please enter a brief summary between 3 and 255 characters.');
        }
        if (mb_strlen($description) < 10 || mb_strlen($description) > 2000) {
            throw new InvalidArgumentException('Please explain the cash amount discrepancy in at least 10 characters (max 2,000).');
        }

        $this->requireAuthorizedCustomer($customerId);

        $evidencePath = null;
        if ($evidenceFile !== null && isset($evidenceFile['error']) && (int)$evidenceFile['error'] !== UPLOAD_ERR_NO_FILE) {
            $evidencePath = handleSecureUpload($evidenceFile, 'complaints', [
                'image/jpeg',
                'image/png',
                'image/webp',
                'application/pdf',
            ]);
        }

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $booking = $this->lockBooking($bookingId);
            if ((int)$booking['customer_id'] !== $customerId) {
                throw new PaymentAcknowledgmentException('You are not authorized to report a cash discrepancy for this booking.', 403);
            }
            $this->assertPaymentEligible($booking);

            $row = $this->lockPaymentByBooking($bookingId);
            if (!$row) {
                throw new PaymentAcknowledgmentException('No cash payment report exists for this booking.', 404);
            }
            if ($row['status'] === self::STATUS_CONFIRMED) {
                throw new PaymentAcknowledgmentException('This cash payment has already been confirmed and is locked.', 409);
            }
            if ($row['status'] === self::STATUS_DISPUTED) {
                throw new PaymentAcknowledgmentException('A discrepancy dispute has already been submitted for this payment.', 409);
            }
            if ($row['status'] !== self::STATUS_PENDING_CUSTOMER) {
                throw new PaymentAcknowledgmentException('You can only report a discrepancy when a reported cash amount is awaiting confirmation.', 409);
            }
            if ((int)$row['version'] !== $expectedVersion) {
                throw new PaymentAcknowledgmentException(
                    'The worker updated this reported cash amount. Please review the latest amount before submitting a discrepancy.',
                    409
                );
            }

            $dupStmt = $this->pdo->prepare("
                SELECT id FROM complaints
                WHERE booking_id = ? AND complainant_id = ? AND dispute_scope = 'cash_discrepancy'
                FOR UPDATE
            ");
            $dupStmt->execute([$bookingId, $customerId]);
            if ($dupStmt->fetch()) {
                throw new PaymentAcknowledgmentException('A cash discrepancy dispute has already been filed for this booking.', 409);
            }

            $reportedFormatted = number_format((float)$row['reported_amount'], 2);
            $storedDescription = "[Reported cash: ₱{$reportedFormatted} · Payment record v{$expectedVersion}]\n{$description}";
            $workerId = (int)$booking['worker_id'];

            $compInsert = $this->pdo->prepare("
                INSERT INTO complaints (
                    booking_id, complainant_id, against_id, subject,
                    complaint_type, dispute_scope, payment_acknowledgment_id,
                    description, evidence_file, status
                ) VALUES (?, ?, ?, ?, 'cash_discrepancy', 'cash_discrepancy', ?, ?, ?, 'open')
            ");
            $compInsert->execute([
                $bookingId,
                $customerId,
                $workerId,
                $subject,
                (int)$row['id'],
                $storedDescription,
                $evidencePath,
            ]);
            $complaintId = (int)$this->pdo->lastInsertId();

            $updateStmt = $this->pdo->prepare("
                UPDATE booking_payment_acknowledgments
                SET status = 'disputed',
                    confirmed_amount = NULL,
                    customer_responded_at = NOW(3),
                    complaint_id = ?
                WHERE id = ?
                  AND status = 'pending_customer'
                  AND version = ?
            ");
            $updateStmt->execute([$complaintId, (int)$row['id'], $expectedVersion]);
            if ($updateStmt->rowCount() !== 1) {
                throw new PaymentAcknowledgmentException('Unable to submit discrepancy because the payment record changed. Refresh and retry.', 409);
            }

            $this->recordEvent(
                (int)$row['id'],
                $bookingId,
                $customerId,
                'customer',
                'customer_disputed',
                self::STATUS_PENDING_CUSTOMER,
                self::STATUS_DISPUTED,
                (string)$row['reported_amount'],
                null,
                $expectedVersion,
                mb_substr($subject . ': ' . $description, 0, 1000)
            );

            $this->sendNotification(
                $workerId,
                'payment',
                "Cash Discrepancy Reported (Booking #{$bookingId})",
                "{$booking['customer_name']} reported a discrepancy regarding the ₱{$reportedFormatted} cash amount for {$booking['service_name']} (Booking #{$bookingId}). Administrator review is pending (Case #{$complaintId}).",
                "booking:{$bookingId}:payment_disputed:v{$expectedVersion}:{$workerId}"
            );

            if ($startedTx) {
                $this->pdo->commit();
            }

            $record = $this->getById((int)$row['id']) ?? [];
            $record['complaint_id'] = $complaintId;
            return $record;
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($evidencePath !== null) {
                $uploadPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR
                    . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $evidencePath);
                if (is_file($uploadPath)) {
                    @unlink($uploadPath);
                }
            }
            throw $e;
        }
    }

    /**
     * Fetch payment acknowledgment rows keyed by booking_id.
     */
    public static function getForBookings(PDO $pdo, array $bookingIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn(int $id): bool => $id > 0)));
        if (!$cleanIds || !self::installed($pdo)) {
            return [];
        }

        $ph = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $pdo->prepare("
            SELECT pa.*,
                   c.status AS complaint_status,
                   c.subject AS complaint_subject,
                   c.admin_notes AS complaint_admin_notes
            FROM booking_payment_acknowledgments pa
            LEFT JOIN complaints c ON c.id = pa.complaint_id
            WHERE pa.booking_id IN ($ph)
        ");
        $stmt->execute($cleanIds);
        $byBooking = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byBooking[(int)$row['booking_id']] = $row;
        }
        return $byBooking;
    }

    public static function getForBooking(PDO $pdo, int $bookingId): ?array
    {
        if ($bookingId <= 0) {
            return null;
        }
        $rows = self::getForBookings($pdo, [$bookingId]);
        return $rows[$bookingId] ?? null;
    }

    public static function getEventsForBooking(PDO $pdo, int $bookingId): array
    {
        if ($bookingId <= 0 || !self::installed($pdo)) {
            return [];
        }
        $stmt = $pdo->prepare("
            SELECT e.*, u.name AS actor_name
            FROM booking_payment_events e
            JOIN users u ON u.id = e.actor_id
            WHERE e.booking_id = ?
            ORDER BY e.id DESC
        ");
        $stmt->execute([$bookingId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Compute worker payment KPI totals strictly from booking_payment_acknowledgments.
     * Historical worker_profiles.total_earnings is intentionally never mutated or overwritten.
     */
    public static function getWorkerEarningsSummary(PDO $pdo, int $workerId): array
    {
        $empty = [
            'confirmed_total' => 0.0,
            'confirmed_count' => 0,
            'pending_count' => 0,
            'pending_amount' => 0.0,
            'not_received_count' => 0,
            'unrecorded_completed_count' => 0,
            'disputed_count' => 0,
        ];
        if (!self::installed($pdo)) {
            return $empty;
        }

        $stmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN pa.status = 'confirmed' THEN pa.confirmed_amount ELSE 0 END), 0) AS confirmed_total,
                SUM(CASE WHEN pa.status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_count,
                SUM(CASE WHEN pa.status = 'pending_customer' THEN 1 ELSE 0 END) AS pending_count,
                COALESCE(SUM(CASE WHEN pa.status = 'pending_customer' THEN pa.reported_amount ELSE 0 END), 0) AS pending_amount,
                SUM(CASE WHEN pa.status = 'not_received' THEN 1 ELSE 0 END) AS not_received_count,
                SUM(CASE WHEN pa.status = 'disputed' THEN 1 ELSE 0 END) AS disputed_count,
                SUM(CASE WHEN b.status = 'completed' AND pa.id IS NULL THEN 1 ELSE 0 END) AS unrecorded_completed_count
            FROM bookings b
            LEFT JOIN booking_payment_acknowledgments pa ON pa.booking_id = b.id
            WHERE b.worker_id = ? AND b.status = 'completed'
        ");
        $stmt->execute([$workerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $empty;
        }
        return [
            'confirmed_total' => (float)$row['confirmed_total'],
            'confirmed_count' => (int)$row['confirmed_count'],
            'pending_count' => (int)$row['pending_count'],
            'pending_amount' => (float)$row['pending_amount'],
            'not_received_count' => (int)$row['not_received_count'],
            'unrecorded_completed_count' => (int)$row['unrecorded_completed_count'],
            'disputed_count' => (int)$row['disputed_count'],
        ];
    }

    /**
     * Completed bookings needing worker payment action, customer acknowledgment, or dispute review.
     */
    public static function getWorkerPendingAcknowledgments(PDO $pdo, int $workerId, int $limit = 6): array
    {
        if (!self::installed($pdo)) {
            return [];
        }
        $stmt = $pdo->prepare("
            SELECT b.id AS booking_id, b.booking_model, b.scheduled_at, b.completed_at, b.updated_at,
                   " . BookingPricing::displayTotalSql('b') . " AS estimated_labor_cost, b.customer_id,
                   " . BookingPricing::serviceScopeSql('b', 'cat') . " AS service_name, cat.icon AS service_icon,
                   cu.name AS customer_name,
                   pa.id AS payment_id, pa.status AS payment_status,
                   pa.reported_amount, pa.worker_note, pa.version,
                   pa.worker_submitted_at, pa.complaint_id,
                   comp.status AS complaint_status
            FROM bookings b
            LEFT JOIN categories cat ON cat.id = b.category_id
            JOIN users cu ON cu.id = b.customer_id
            LEFT JOIN booking_payment_acknowledgments pa ON pa.booking_id = b.id
            LEFT JOIN complaints comp ON comp.id = pa.complaint_id
            WHERE b.worker_id = ?
              AND b.status = 'completed'
              AND (pa.id IS NULL OR pa.status IN ('not_received', 'pending_customer', 'disputed'))
            ORDER BY
              CASE
                WHEN pa.id IS NULL THEN 0
                WHEN pa.status = 'not_received' THEN 1
                WHEN pa.status = 'disputed' THEN 2
                ELSE 3
              END ASC,
              COALESCE(b.completed_at, b.updated_at) DESC,
              b.id DESC
            LIMIT ?
        ");
        $stmt->execute([$workerId, max(1, $limit)]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Worker cash earnings history (recent confirmed subset on dashboard, or filtered list in reports).
     */
    public static function getWorkerEarningsHistory(
        PDO $pdo,
        int $workerId,
        int $limit = 5,
        int $offset = 0,
        string $statusFilter = 'confirmed'
    ): array {
        if (!self::installed($pdo)) {
            return ['rows' => [], 'total' => 0];
        }

        $where = 'pa.worker_id = ?';
        $params = [$workerId];
        if (in_array($statusFilter, [
            self::STATUS_CONFIRMED,
            self::STATUS_PENDING_CUSTOMER,
            self::STATUS_NOT_RECEIVED,
            self::STATUS_DISPUTED,
        ], true)) {
            $where .= ' AND pa.status = ?';
            $params[] = $statusFilter;
        }

        $countStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM booking_payment_acknowledgments pa
            JOIN bookings b ON b.id = pa.booking_id
            WHERE {$where} AND b.status = 'completed'
        ");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $scopeSql = BookingPricing::serviceScopeSql('b', 'cat');
        $listStmt = $pdo->prepare("
            SELECT pa.*,
                   b.booking_model, b.scheduled_at, b.completed_at, " . BookingPricing::displayTotalSql('b') . " AS estimated_labor_cost,
                   {$scopeSql} AS service_name, cat.icon AS service_icon,
                   cu.name AS customer_name,
                   comp.status AS complaint_status
            FROM booking_payment_acknowledgments pa
            JOIN bookings b ON b.id = pa.booking_id
            LEFT JOIN categories cat ON cat.id = b.category_id
            JOIN users cu ON cu.id = pa.customer_id
            LEFT JOIN complaints comp ON comp.id = pa.complaint_id
            WHERE {$where} AND b.status = 'completed'
            ORDER BY COALESCE(pa.customer_responded_at, pa.worker_submitted_at) DESC, pa.id DESC
            LIMIT ? OFFSET ?
        ");
        $listParams = array_merge($params, [max(1, $limit), max(0, $offset)]);
        $listStmt->execute($listParams);

        return [
            'rows' => $listStmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
        ];
    }

    /**
     * Aggregate summary strictly representing participant cash acknowledgments (never platform revenue).
     */
    public static function getAdminPaymentSummary(PDO $pdo): array
    {
        $empty = [
            'confirmed_count' => 0,
            'confirmed_total' => 0.0,
            'pending_count' => 0,
            'pending_total' => 0.0,
            'not_received_count' => 0,
            'disputed_count' => 0,
        ];
        if (!self::installed($pdo)) {
            return $empty;
        }
        $row = $pdo->query("
            SELECT
                SUM(CASE WHEN pa.status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_count,
                COALESCE(SUM(CASE WHEN pa.status = 'confirmed' THEN pa.confirmed_amount ELSE 0 END), 0) AS confirmed_total,
                SUM(CASE WHEN pa.status = 'pending_customer' THEN 1 ELSE 0 END) AS pending_count,
                COALESCE(SUM(CASE WHEN pa.status = 'pending_customer' THEN pa.reported_amount ELSE 0 END), 0) AS pending_total,
                SUM(CASE WHEN pa.status = 'not_received' THEN 1 ELSE 0 END) AS not_received_count,
                SUM(CASE WHEN pa.status = 'disputed' THEN 1 ELSE 0 END) AS disputed_count
            FROM booking_payment_acknowledgments pa
            JOIN bookings b ON b.id = pa.booking_id
            WHERE b.status = 'completed'
        ")->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return $empty;
        }
        return [
            'confirmed_count' => (int)$row['confirmed_count'],
            'confirmed_total' => (float)$row['confirmed_total'],
            'pending_count' => (int)$row['pending_count'],
            'pending_total' => (float)$row['pending_total'],
            'not_received_count' => (int)$row['not_received_count'],
            'disputed_count' => (int)$row['disputed_count'],
        ];
    }

    private function requireAuthorizedWorker(int $workerId): void
    {
        $stmt = $this->pdo->prepare("
            SELECT id, role, is_active, is_verified, email_verified_at
            FROM users
            WHERE id = ?
        ");
        $stmt->execute([$workerId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || $user['role'] !== 'worker' || !(bool)$user['is_active']) {
            throw new PaymentAcknowledgmentException('An active worker account is required for this action.', 403);
        }
        if (!(bool)$user['is_verified'] || empty($user['email_verified_at'])) {
            throw new PaymentAcknowledgmentException('Your worker account must be verified before recording cash payments.', 403);
        }
    }

    private function requireAuthorizedCustomer(int $customerId): void
    {
        $stmt = $this->pdo->prepare('SELECT id, role, is_active FROM users WHERE id = ?');
        $stmt->execute([$customerId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || $user['role'] !== 'customer' || !(bool)$user['is_active']) {
            throw new PaymentAcknowledgmentException('An active customer account is required for this action.', 403);
        }
    }

    public function customerRecordPaid(int $bookingId, int $customerId, mixed $rawAmount, mixed $rawNote = ''): array
    {
        if (!is_string($rawNote)) {
            throw new InvalidArgumentException('Payment note must be text.');
        }
        $note = trim($rawNote);
        if (mb_strlen($note) > 500) {
            throw new InvalidArgumentException('Payment note cannot exceed 500 characters.');
        }
        $amount = validatedDecimal($rawAmount, 'Cash paid', 0.01, 99999999.99, 2);
        $amountStr = number_format($amount, 2, '.', '');

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $booking = $this->lockBooking($bookingId);
            if ((int)$booking['customer_id'] !== $customerId) {
                throw new PaymentAcknowledgmentException('You are not authorized to record cash payment for this booking.', 403);
            }
            $this->assertPaymentEligible($booking);
            $existing = $this->lockPaymentByBooking($bookingId);
            if ($existing) {
                if ($existing['status'] === self::STATUS_CONFIRMED) {
                    throw new PaymentAcknowledgmentException('This cash payment has already been confirmed.', 409);
                }
                if ($existing['status'] === self::STATUS_DISPUTED) {
                    throw new PaymentAcknowledgmentException('This cash payment is under discrepancy review and cannot be modified.', 409);
                }
                $mismatch = $existing['reported_amount'] !== null && number_format((float)$existing['reported_amount'], 2, '.', '') !== $amountStr;
                $newStatus = $mismatch ? self::STATUS_DISPUTED : (string)$existing['status'];
                $this->pdo->prepare('UPDATE booking_payment_acknowledgments SET customer_reported_amount=?, customer_reported_at=NOW(3), customer_payment_note=?, status=? WHERE id=?')
                    ->execute([$amountStr, $note !== '' ? $note : null, $newStatus, (int)$existing['id']]);
            } else {
                $this->pdo->prepare("INSERT INTO booking_payment_acknowledgments (booking_id, worker_id, customer_id, status, customer_reported_amount, customer_reported_at, customer_payment_note, version) VALUES (?, ?, ?, 'not_received', ?, NOW(3), ?, 1)")
                    ->execute([$bookingId, (int)$booking['worker_id'], $customerId, $amountStr, $note !== '' ? $note : null]);
            }
            if ($startedTx) {
                $this->pdo->commit();
            }
            return $this->getForBooking($this->pdo, $bookingId);
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function assertPaymentEligible(array $booking): void
    {
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
            if (!in_array(($booking['status'] ?? ''), ['completed', 'in_progress', 'cancelled'], true)) {
                throw new PaymentAcknowledgmentException('Cash payment requires a completed, active, or settled booking.', 422);
            }
            return;
        }
        if (($booking['status'] ?? '') !== 'completed') {
            throw new PaymentAcknowledgmentException('Cash payment can only be recorded after the booking is completed.', 422);
        }
    }

    private function lockBooking(int $bookingId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT b.id, b.customer_id, b.worker_id, b.status, b.booking_model, b.estimated_labor_cost,
                   c.name AS service_name,
                   wu.name AS worker_name,
                   cu.name AS customer_name
            FROM bookings b
            LEFT JOIN categories c ON b.category_id = c.id
            JOIN users wu ON b.worker_id = wu.id
            JOIN users cu ON b.customer_id = cu.id
            WHERE b.id = ?
            FOR UPDATE
        ");
        $stmt->execute([$bookingId]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            throw new PaymentAcknowledgmentException('Booking not found.', 404);
        }
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
            if (!SpecificQuoteSettlementService::schemaReady($this->pdo)) {
                assertLegacyBookingModel($booking);
            }
            $settlement = SpecificQuoteSettlementService::approvedForBooking($this->pdo, $bookingId);
            if (!$settlement || (float)$settlement['approved_settlement_amount'] <= 0) {
                throw new PaymentAcknowledgmentException('Specific-service requests cannot use legacy booking actions until a cash settlement is mutually approved.', 409);
            }
        } else {
            assertLegacyBookingModel($booking);
        }
        return $booking;
    }

    private function lockPaymentByBooking(int $bookingId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM booking_payment_acknowledgments WHERE booking_id = ? FOR UPDATE');
        $stmt->execute([$bookingId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function getById(int $paymentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM booking_payment_acknowledgments WHERE id = ?');
        $stmt->execute([$paymentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function recordEvent(
        int $paymentId,
        int $bookingId,
        int $actorId,
        string $actorRole,
        string $eventType,
        ?string $prevStatus,
        string $newStatus,
        ?string $prevAmount,
        ?string $newAmount,
        int $version,
        ?string $note
    ): void {
        $stmt = $this->pdo->prepare("
            INSERT INTO booking_payment_events (
                payment_id, booking_id, actor_id, actor_role, event_type,
                previous_status, new_status, previous_amount, new_amount,
                record_version, note, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3))
        ");
        $stmt->execute([
            $paymentId,
            $bookingId,
            $actorId,
            $actorRole,
            $eventType,
            $prevStatus,
            $newStatus,
            $prevAmount,
            $newAmount,
            $version,
            $note,
        ]);
    }

    private function sendNotification(int $userId, string $type, string $title, string $message, string $dedupeKey): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO notifications (user_id, title, message, type, dedupe_key)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE id = id
        ");
        $stmt->execute([$userId, $title, $message, $type, $dedupeKey]);
    }
}
