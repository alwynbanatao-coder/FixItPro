<?php
/**
 * FixItPro — Cash Payment Acknowledgment API
 * POST /api/payment_acknowledgment.php
 *
 * Actions:
 *   Worker:   record_cash, mark_not_received
 *   Customer: confirm_payment, report_discrepancy
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/PaymentAcknowledgmentService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

requireLogin();

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
$jsonInput = str_contains($contentType, 'application/json')
    ? json_decode(file_get_contents('php://input'), true)
    : null;
if (!is_array($jsonInput)) {
    $jsonInput = [];
}

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
    || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || (($_POST['ajax'] ?? ($jsonInput['ajax'] ?? '')) === '1')
    || str_contains($contentType, 'application/json');

$respond = static function (bool $success, int $statusCode, array $payload, ?string $redirectTarget = null) use ($wantsJson): never {
    if ($wantsJson || $redirectTarget === null) {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['success' => $success] + $payload);
        exit;
    }

    flash($success ? 'success' : 'error', (string)($payload['message'] ?? $payload['error'] ?? ($success ? 'Saved.' : 'Action failed.')));
    redirect($redirectTarget);
};

$csrfToken = $_POST['csrf_token'] ?? ($jsonInput['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if (!isValidCsrfToken(is_string($csrfToken) ? $csrfToken : '')) {
    $respond(false, 403, ['error' => 'Invalid or expired security token. Please refresh the page and try again.']);
}

$action = $_POST['action'] ?? ($jsonInput['action'] ?? '');
$rawBookingId = $_POST['booking_id'] ?? ($jsonInput['booking_id'] ?? null);
$redirectTo = $_POST['redirect_to'] ?? ($jsonInput['redirect_to'] ?? null);
$safeRedirect = null;
if (is_string($redirectTo) && str_starts_with($redirectTo, '/') && !str_starts_with($redirectTo, '//') && !str_contains($redirectTo, "\r") && !str_contains($redirectTo, "\n")) {
    $safeRedirect = $redirectTo;
}

$currentUser = getCurrentUser();
$userId = (int)($currentUser['id'] ?? 0);
$role = (string)($currentUser['role'] ?? '');

if (!is_string($action) || !in_array($action, ['record_cash', 'mark_not_received', 'confirm_payment', 'report_discrepancy', 'customer_record_paid'], true)) {
    $respond(false, 400, ['error' => 'Unsupported payment acknowledgment action.'], $safeRedirect);
}

$bookingId = is_string($rawBookingId) || is_int($rawBookingId)
    ? filter_var($rawBookingId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]])
    : false;
if ($bookingId === false) {
    $respond(false, 400, ['error' => 'A valid booking ID is required.'], $safeRedirect);
}

$pdo = getDB();
if (!PaymentAcknowledgmentService::installed($pdo)) {
    $respond(false, 503, ['error' => 'Cash payment acknowledgment storage is not installed yet. Run the database migration first.'], $safeRedirect);
}

$service = new PaymentAcknowledgmentService($pdo);

try {
    if (in_array($action, ['record_cash', 'mark_not_received'], true)) {
        if ($role !== ROLE_WORKER) {
            $respond(false, 403, ['error' => 'Only the assigned worker can submit or update cash payment reports.'], $safeRedirect);
        }
        $note = $_POST['worker_note'] ?? ($jsonInput['worker_note'] ?? '');
        if ($action === 'record_cash') {
            $rawAmount = $_POST['reported_amount'] ?? ($jsonInput['reported_amount'] ?? null);
            $payment = $service->recordCash($bookingId, $userId, $rawAmount, $note);
            $message = 'Cash payment of ₱' . number_format((float)$payment['reported_amount'], 2) . ' recorded and sent to the customer for acknowledgment.';
        } else {
            $payment = $service->markNotReceived($bookingId, $userId, $note);
            $message = 'Marked booking #' . $bookingId . ' as cash payment not yet received.';
        }
        $respond(true, 200, ['message' => $message, 'payment' => $payment], $safeRedirect);
    }

    if ($role !== ROLE_CUSTOMER) {
        $respond(false, 403, ['error' => 'Only the booking customer can confirm or dispute reported cash payments.'], $safeRedirect);
    }

    $expectedVersion = $_POST['expected_version'] ?? ($jsonInput['expected_version'] ?? null);

    if ($action === 'customer_record_paid') {
        $rawAmount = $_POST['paid_amount'] ?? ($jsonInput['paid_amount'] ?? null);
        $note = $_POST['customer_note'] ?? ($jsonInput['customer_note'] ?? '');
        $payment = $service->customerRecordPaid($bookingId, $userId, $rawAmount, $note);
        $respond(true, 200, [
            'message' => 'Customer cash payment report of ₱' . number_format((float)$payment['customer_reported_amount'], 2) . ' recorded.',
            'payment' => $payment,
        ], $safeRedirect);
    }

    if ($action === 'confirm_payment') {
        $expectedAmount = $_POST['expected_amount'] ?? ($jsonInput['expected_amount'] ?? null);
        $payment = $service->confirmPayment($bookingId, $userId, $expectedVersion, $expectedAmount);
        $respond(true, 200, [
            'message' => 'Cash payment of ₱' . number_format((float)$payment['confirmed_amount'], 2) . ' confirmed.',
            'payment' => $payment,
        ], $safeRedirect);
    }

    $subject = $_POST['subject'] ?? ($jsonInput['subject'] ?? '');
    $description = $_POST['description'] ?? ($jsonInput['description'] ?? '');
    $evidence = $_FILES['evidence'] ?? null;
    $result = $service->reportDiscrepancy($bookingId, $userId, $expectedVersion, $subject, $description, $evidence);
    $respond(true, 200, [
        'message' => 'Cash discrepancy report #' . (int)$result['complaint_id'] . ' submitted for administrator review.',
        'payment' => $result,
        'complaint_id' => (int)$result['complaint_id'],
    ], $safeRedirect);
} catch (PaymentAcknowledgmentException $e) {
    $respond(false, $e->getHttpStatus(), ['error' => $e->getMessage()], $safeRedirect);
} catch (DomainException $e) {
    $status = $e->getCode() >= 400 && $e->getCode() <= 499 ? (int)$e->getCode() : 409;
    $respond(false, $status, ['error' => $e->getMessage()], $safeRedirect);
} catch (InvalidArgumentException | RuntimeException $e) {
    $respond(false, 422, ['error' => $e->getMessage()], $safeRedirect);
} catch (Throwable $e) {
    error_log('Cash payment acknowledgment API error: ' . $e->getMessage());
    $respond(false, 500, ['error' => 'Could not process the cash payment action. Please try again.'], $safeRedirect);
}

