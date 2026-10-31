<?php
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/numeric_validation.php';

/** Complete a pending billing review exactly once; all effects share the row lock. */
function approveOvertimeBilling(PDO $pdo, int $adminId, array $input): array {
    $bookingId = validatedInteger($input['booking_id'] ?? null, 'Booking ID', 1, 2147483647);
    $price = validatedDecimal($input['confirmed_price'] ?? null, 'Confirmed price', 0, 99999999.99);
    $hours = validatedDecimal($input['confirmed_hours'] ?? null, 'Billable hours', 0.5, 24);
    if (abs($hours * 2 - round($hours * 2)) > 0.000001) {
        throw new InvalidArgumentException('Billable hours must use half-hour increments.');
    }
    $notes = $input['admin_notes'] ?? null;
    if (!is_string($notes) || trim($notes) === '' || mb_strlen($notes) > 2000) {
        throw new InvalidArgumentException('Provide an audit justification of 1–2000 characters.');
    }
    $notes = trim($notes);
    if ($pdo->inTransaction()) {
        throw new LogicException('Billing approval requires its own transaction.');
    }
    $pdo->beginTransaction();
    try {
        $actor = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_active=1 LOCK IN SHARE MODE");
        $actor->execute([$adminId]);
        if (!$actor->fetchColumn() || !hasRole(ROLE_ADMIN) || (int)($_SESSION['user_id'] ?? 0) !== $adminId) {
            throw new RuntimeException('An active administrator is required.');
        }
        $query = $pdo->prepare('SELECT * FROM bookings WHERE id=? FOR UPDATE');
        $query->execute([$bookingId]);
        $booking = $query->fetch();
        if (!$booking || $booking['status'] !== 'completed' || (int)$booking['requires_admin_review'] !== 1) {
            throw new RuntimeException('Booking not found or its billing review is no longer pending.');
        }
        $update = $pdo->prepare("UPDATE bookings SET total_price=?, duration_hours=?, requires_admin_review=0, updated_at=NOW() WHERE id=? AND status='completed' AND requires_admin_review=1");
        $update->execute([$price, $hours, $bookingId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('This billing review has already been resolved.');
        }
        $history = $pdo->prepare("INSERT INTO booking_status_history (booking_id,from_status,to_status,changed_by,actor_role,reason) VALUES (?,'completed','completed',?,'admin',?)");
        $history->execute([$bookingId, $adminId, "Admin finalized overtime billing: $hours hrs at ₱" . number_format($price, 2) . '. Notes: ' . $notes]);
        $notification = $pdo->prepare("INSERT INTO notifications (user_id,type,title,message) VALUES (?,'booking',?,?)");
        foreach ([(int)$booking['customer_id'], (int)$booking['worker_id']] as $recipient) {
            $notification->execute([$recipient, 'Billing Confirmed for Booking #' . $bookingId,
                'Administrator finalized job billing at ₱' . number_format($price, 2) . " ($hours billable hrs)."]);
        }
        recordAdminAudit($pdo, $adminId, 'booking.overtime_confirmed', 'booking', $bookingId, $notes,
            ['total_price' => $booking['total_price'], 'duration_hours' => $booking['duration_hours'], 'requires_admin_review' => 1],
            ['total_price' => $price, 'duration_hours' => $hours, 'requires_admin_review' => 0]);
        $pdo->commit();
        return ['booking_id' => $bookingId, 'price' => $price, 'hours' => $hours];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}
