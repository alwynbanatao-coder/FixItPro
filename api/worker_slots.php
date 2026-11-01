<?php
/**
 * Worker Availability Time Slots API
 * GET /api/worker_slots.php?worker_id=X&date=YYYY-MM-DD
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

header('Content-Type: application/json; charset=UTF-8');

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
    $result = $service->getAvailableSlots($workerId, $date, $_GET['duration_hours'] ?? 2);
    http_response_code(200);
    echo json_encode(array_merge(['success' => true], $result));
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
