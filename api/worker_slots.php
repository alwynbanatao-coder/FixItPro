<?php
/**
 * Worker Availability Time Slots API
 * GET /api/worker_slots.php?worker_id=X&date=YYYY-MM-DD
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';
require_once __DIR__ . '/../includes/booking_errors.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if ((isset($_GET['worker_id']) && (!is_string($_GET['worker_id']) || !ctype_digit($_GET['worker_id'])))
    || (isset($_GET['date']) && (!is_string($_GET['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $_GET['date'])
        || date('Y-m-d', strtotime($_GET['date'])) !== $_GET['date']))) {
    http_response_code(400);
    echo json_encode(['success'=>false,'error'=>'Choose a valid worker and appointment date.']);
    exit;
}

$workerId = (int)($_GET['worker_id'] ?? 0);
$date     = trim($_GET['date'] ?? date('Y-m-d'));

if ($workerId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Please provide a valid worker ID.']);
    exit;
}

$pdo = getDB();
$userId = $_SESSION['user_id'] ?? 0;
$userRole = $_SESSION['user_role'] ?? 'guest';

$service = new BookingService($pdo, (int)$userId, (string)$userRole);

try {
    $category = $_GET['category'] ?? null;
    if ($category !== null && (!is_string($category) || !ctype_digit($category) || (int)$category < 1)) throw new InvalidArgumentException('Choose a valid service.');
    if ($category !== null) {
        $ctx = (new AppointmentValidator($pdo))->getWorkerContext($workerId);
        $q=$pdo->prepare("SELECT 1 FROM worker_services ws JOIN categories c ON c.id=ws.category_id AND c.is_active=1 WHERE ws.worker_id=? AND ws.category_id=? AND ws.status='eligible'");
        $q->execute([$ctx['profile_id'] ?? 0,(int)$category]);
        if (!$q->fetchColumn()) throw new InvalidArgumentException('This worker no longer offers the selected service.');
    }
    $result = $service->getAvailableSlots($workerId, $date, $_GET['duration_hours'] ?? 2, $category === null ? null : (int)$category);
    http_response_code(200);
    echo json_encode(array_merge(['success' => true], $result));
} catch (Throwable $e) {
    $failure = bookingErrorResponse($e, 'slots');
    http_response_code($failure['expected'] ? ($e instanceof InvalidArgumentException ? 400 : 404) : 500);
    echo json_encode(['success' => false, 'error' => $failure['message']]);
}
