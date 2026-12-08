<?php
require_once __DIR__.'/booking_model.php';
require_once __DIR__ . '/numeric_validation.php';
require_once __DIR__ . '/classes/SpecificQuoteReviewService.php';

/** Persist one completed-booking review, rating cache and notification together. */
function submitBookingReview(PDO $pdo, int $customerId, int $bookingId, array $input): bool {
    $scores=[];
    foreach (['punctuality_rating','quality_rating','communication_rating'] as $field) {
        $scores[]=validatedInteger($input[$field] ?? null, 'Each review score', 1, 5);
    }
    $comment=$input['comment'] ?? '';
    if (!is_string($comment)) throw new InvalidArgumentException('Please provide a valid review comment.');
    $comment=trim($comment);
    if ($pdo->inTransaction()) throw new LogicException('Review submission requires its own transaction.');
    // Lookup outside the transaction so a lock wait cannot pin an old rating snapshot.
    // Assignment and ownership are revalidated using the locked booking below.
    $lookup=$pdo->prepare('SELECT worker_id FROM bookings WHERE id=? AND customer_id=?');
    $lookup->execute([$bookingId,$customerId]);$workerId=(int)$lookup->fetchColumn();
    if (!$workerId) throw new DomainException('Booking not found or not eligible for review.');
    $pdo->beginTransaction();
    try {
        // Match booking lifecycle lock order and serialize rating-cache updates.
        $profile=$pdo->prepare('SELECT id FROM worker_profiles WHERE user_id=? FOR UPDATE');
        $profile->execute([$workerId]);
        if (!$profile->fetchColumn()) throw new DomainException('Booking not found or not eligible for review.');
        $booking=$pdo->prepare('SELECT worker_id,customer_id,status,booking_model FROM bookings WHERE id=? FOR UPDATE');
        $booking->execute([$bookingId]);$current=$booking->fetch();
        if($current)assertLegacyBookingModel($current);
        if (!$current || (int)$current['customer_id']!==$customerId || (int)$current['worker_id']!==$workerId || $current['status']!=='completed') throw new DomainException('Booking not found or not eligible for review.');
        $actor=$pdo->prepare("SELECT name FROM users WHERE id=? AND role='customer' AND is_active=1 LOCK IN SHARE MODE");
        $actor->execute([$customerId]);$name=$actor->fetchColumn();
        if ($name===false) throw new DomainException('An active customer account is required to submit a review.');
        $existing=$pdo->prepare('SELECT id FROM reviews WHERE booking_id=? FOR UPDATE');
        $existing->execute([$bookingId]);
        if ($existing->fetchColumn()) { $pdo->commit(); return false; }
        $rating=(int)round(array_sum($scores)/3);
        $pdo->prepare('INSERT INTO reviews (booking_id,customer_id,worker_id,rating,punctuality_rating,quality_rating,communication_rating,comment) VALUES (?,?,?,?,?,?,?,?)')->execute([$bookingId,$customerId,$workerId,$rating,...$scores,$comment]);
        SpecificQuoteReviewService::recalculateWorkerAvgRating($pdo, $workerId);
        $message=$name.' rated your service '.$rating.'/5 stars.' . ($comment ? ' — "'.mb_substr($comment,0,80).(mb_strlen($comment)>80?'…':'').'"' : '');
        $pdo->prepare("INSERT INTO notifications (user_id,title,message,type,dedupe_key) VALUES (?,'New Review Received',?,'review',?) ON DUPLICATE KEY UPDATE id=id")->execute([$workerId,$message,'booking:'.$bookingId.':customer_review:'.$workerId]);
        $pdo->commit();return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}
