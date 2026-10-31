<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/auth.php';
requireLogin();

$pdo = getDB();
$userId = $_SESSION['user_id'];
$action = $_GET['action'] ?? '';
$bookingId = (int)($_GET['booking_id'] ?? 0);

if (!$bookingId) { http_response_code(400); die(json_encode(['error'=>'Missing booking ID'])); }

// Check permission
$stmt = $pdo->prepare('SELECT customer_id, worker_id FROM bookings WHERE id = ?');
$stmt->execute([$bookingId]);
$booking = $stmt->fetch();
if (!$booking || ($booking['customer_id'] != $userId && $booking['worker_id'] != $userId)) {
    http_response_code(403); die(json_encode(['error'=>'Forbidden']));
}

$otherUserId = ($userId == $booking['customer_id']) ? $booking['worker_id'] : $booking['customer_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send') {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($data['csrf_token'] ?? '');
    if (!isValidCsrfToken($csrfToken)) {
        http_response_code(403);
        die(json_encode(['error' => 'Invalid CSRF token']));
    }
    $msg = trim($data['message'] ?? '');
    if ($msg) {
        $stmt = $pdo->prepare('INSERT INTO messages (booking_id, sender_id, receiver_id, message) VALUES (?, ?, ?, ?)');
        $stmt->execute([$bookingId, $userId, $otherUserId, $msg]);
        echo json_encode(['success'=>true]);
    } else {
        echo json_encode(['error'=>'Empty message']);
    }
    exit;
}

if ($action === 'fetch') {
    $lastId = (int)($_GET['last_id'] ?? 0);
    $stmt = $pdo->prepare('
        SELECT m.*, u.name as sender_name 
        FROM messages m 
        JOIN users u ON m.sender_id = u.id 
        WHERE m.booking_id = ? AND m.id > ? 
        ORDER BY m.id ASC
    ');
    $stmt->execute([$bookingId, $lastId]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($messages as &$m) {
        $m['is_mine'] = ($m['sender_id'] == $userId);
        $m['time'] = date('g:i A', strtotime($m['created_at']));
    }
    echo json_encode(['messages' => $messages]);
    exit;
}

echo json_encode(['error'=>'Invalid action']);
