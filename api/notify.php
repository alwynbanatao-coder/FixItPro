<?php
/**
 * Notifications API
 * GET  /api/notify.php              → returns unread notifications for current user
 * POST /api/notify.php?action=read&id=X  → mark as read
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/booking_maintenance.php';

header('Content-Type: application/json');
requireLogin();

$pdo    = getDB();
$userId = $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (($_POST['action'] ?? '') !== 'read') {
        http_response_code(400);
        echo json_encode(['error' => 'Unknown notification action.']);
        exit;
    }
    $id = (int)($_POST['id'] ?? 0);
    if ($id) {
        $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?')->execute([$id,$userId]);
    } else {
        $pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?')->execute([$userId]);
    }
    echo json_encode(['success' => true]); exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

runNotificationPollMaintenance($pdo);

$stmt = $pdo->prepare("
    SELECT id,title,message,type,is_read,created_at
    FROM notifications WHERE user_id=?
    ORDER BY created_at DESC LIMIT 20
");
$stmt->execute([$userId]);
$notifs = $stmt->fetchAll();
$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');
$unreadStmt->execute([$userId]);

echo json_encode([
    'notifications' => $notifs,
    'unread'        => (int)$unreadStmt->fetchColumn(),
]);
