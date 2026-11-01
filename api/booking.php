<?php
/**
 * Booking Action API
 * POST /api/booking.php with an allowed role-specific booking action.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Method Not Allowed. Use POST.');
}

$action    = $_POST['action'] ?? '';
$bookingId = (int)($_POST['id'] ?? 0);
$csrfToken = $_POST['csrf_token'] ?? '';

// Verify CSRF
if (!isValidCsrfToken($csrfToken)) {
    http_response_code(403); die('Invalid CSRF token.');
}

$pdo    = getDB();
$currentUser = getCurrentUser();
$userId = (int)$currentUser['id'];
$role = (string)$currentUser['role'];

if ($role === ROLE_WORKER && (empty($currentUser['email_verified_at']) || !$currentUser['is_verified']) && in_array($action, ['accept','decline','cancel','start_travel','mark_arrived','request_manual_arrival','start','complete','reschedule'], true)) {
    flash('error', 'Your account must be email-verified and approved before managing bookings.');
    redirect('/worker/dashboard.php');
}

// Load booking
$stmt = $pdo->prepare('SELECT * FROM bookings WHERE id=?');
$stmt->execute([$bookingId]);
$booking = $stmt->fetch();

if (!$booking) {
    flash('error', 'Booking not found.');
    match($role) {
        ROLE_WORKER   => redirect('/worker/dashboard.php'),
        ROLE_CUSTOMER => redirect('/customer/history.php'),
        default       => redirect('/admin/bookings.php'),
    };
}

// Permission check
$allowedActions = match($role) {
    ROLE_CUSTOMER => ['cancel','accept_reschedule','reject_reschedule','approve_manual_arrival','reject_manual_arrival'],
    ROLE_WORKER   => ['accept','decline','cancel','start_travel','mark_arrived','request_manual_arrival','start','complete','reschedule'],
    ROLE_ADMIN    => ['cancel','complete','approve_manual_arrival','reject_manual_arrival'],
    default       => [],
};

if (!in_array($action, $allowedActions)) {
    flash('error','Action not permitted.'); redirectToDashboard();
}

// Guard: worker must own booking, customer must own booking
if ($role === ROLE_WORKER   && $booking['worker_id']   != $userId) { flash('error','Not your booking.'); redirect('/worker/dashboard.php'); }
if ($role === ROLE_CUSTOMER && $booking['customer_id'] != $userId) { flash('error','Not your booking.'); redirect('/customer/history.php'); }

$bookingService = new BookingService($pdo, $userId, $role);
$newStatus = null;

try {
    switch ($action) {
        case 'accept':
            $newStatus = $bookingService->accept($booking);
            break;
        case 'decline':
            $reason = trim($_POST['reason'] ?? '');
            $newStatus = $bookingService->decline($booking, $reason);
            break;
        case 'cancel':
            $newStatus = $bookingService->cancel($booking, (string)($_POST['reason'] ?? ''));
            break;
        case 'reschedule':
            $proposedTime = $_POST['time'] ?? '';
            $newStatus = $bookingService->reschedule($booking, $proposedTime);
            break;
        case 'accept_reschedule':
            $newStatus = $bookingService->acceptReschedule($booking);
            break;
        case 'reject_reschedule':
            $newStatus = $bookingService->rejectReschedule($booking);
            break;
        case 'start_travel':
            $newStatus = $bookingService->startTravel($bookingId);
            break;
        case 'mark_arrived':
            $newStatus = $bookingService->arrived($booking);
            break;
        case 'request_manual_arrival':
            $newStatus = $bookingService->requestManualArrival(
                $bookingId,
                (string)($_POST['reason'] ?? ''),
                (string)($_POST['gps_failure_details'] ?? '')
            );
            break;
        case 'approve_manual_arrival':
        case 'reject_manual_arrival':
            $newStatus = $bookingService->resolveManualArrival(
                $bookingId,
                (int)($_POST['request_id'] ?? 0),
                $action === 'approve_manual_arrival',
                (string)($_POST['resolution_reason'] ?? ''),
                (string)($_POST['independent_evidence'] ?? '')
            );
            break;
        case 'start':
            $newStatus = $bookingService->start($booking);
            break;
        case 'complete':
            $proofImage = $_FILES['proof_image'] ?? null;
            $newStatus = $bookingService->complete($booking, $proofImage);
            break;
    }

    if ($newStatus) {
        if ($newStatus === 'proposal_expired') {
            flash('error', 'The reschedule proposal expired. The original booking remains on record.');
        } elseif ($newStatus === 'manual_arrival_pending') {
            flash('success', 'Manual arrival request sent for customer or administrator confirmation.');
        } elseif ($newStatus === 'manual_arrival_rejected') {
            flash('success', 'Manual arrival was not confirmed; the booking remains accepted.');
        } else {
            flash('success', 'Booking status updated to: ' . ucwords(str_replace('_', ' ', $newStatus)));
        }
    }
} catch (Throwable $e) {
    if (!$e instanceof Exception || (in_array($action, ['accept','start_travel','mark_arrived','request_manual_arrival','approve_manual_arrival','reject_manual_arrival','start'], true) && !$e instanceof DomainException)) {
        error_log('Booking action failed: ' . $e->getMessage());
        flash('error', 'Could not update this booking. Please refresh and try again.');
    } else {
        flash('error', $e->getMessage());
    }
}

// Redirect back
$redirectTarget = $_POST['redirect_to'] ?? '';
if ($redirectTarget && (str_starts_with($redirectTarget, '/') || str_starts_with($redirectTarget, BASE_URL))) {
    redirect($redirectTarget);
}

match($role) {
    ROLE_WORKER   => redirect('/worker/dashboard.php?booking_id=' . $bookingId . '#activeJobHandoffSection'),
    ROLE_CUSTOMER => redirect('/customer/history.php'),
    default       => redirect('/admin/bookings.php'),
};
