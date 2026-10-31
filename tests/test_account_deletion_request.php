<?php
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/account_deletion.php';

$pdo = getDB();
$suffix = bin2hex(random_bytes(6));
$customerId = 0;
$adminId = 0;
$requestId = 0;

try {
    $insertUser = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified)
        VALUES (?, ?, ?, ?, 1, 1)
    ");
    $insertUser->execute([
        'Deletion Request Test Customer',
        "deletion-customer-$suffix@example.test",
        password_hash('SyntheticPass123!', PASSWORD_DEFAULT),
        'customer',
    ]);
    $customerId = (int)$pdo->lastInsertId();
    $insertUser->execute([
        'Deletion Request Test Admin',
        "deletion-admin-$suffix@example.test",
        password_hash('SyntheticPass123!', PASSWORD_DEFAULT),
        'admin',
    ]);
    $adminId = (int)$pdo->lastInsertId();

    $requestId = submitAccountDeletionRequest($pdo, $customerId);
    $againId = submitAccountDeletionRequest($pdo, $customerId);
    if ($requestId <= 0 || $againId !== $requestId) {
        throw new RuntimeException('Repeated submissions created duplicate pending requests.');
    }

    $requestStmt = $pdo->prepare("
        SELECT status FROM account_deletion_requests
        WHERE id=? AND user_id=?
    ");
    $requestStmt->execute([$requestId, $customerId]);
    if ($requestStmt->fetchColumn() !== 'pending') {
        throw new RuntimeException('Account deletion request was not left pending for administrator review.');
    }
    $accountStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id=? AND role=?');
    $accountStmt->execute([$customerId, 'customer']);
    if ((int)$accountStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Submitting a request deleted or altered the customer account.');
    }

    $notificationStmt = $pdo->prepare("
        SELECT COUNT(*) FROM notifications
        WHERE user_id=? AND dedupe_key=?
    ");
    $notificationStmt->execute([$adminId, 'account-deletion-request:' . $requestId . ':admin:' . $adminId]);
    if ((int)$notificationStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Active administrator did not receive exactly one request notification.');
    }
    echo "PASS: Account deletion request is pending, preserves the account, notifies admin once, and deduplicates repeated submissions.\n";
} finally {
    if ($requestId > 0) {
        $pdo->prepare('DELETE FROM account_deletion_requests WHERE id=?')->execute([$requestId]);
    }
    if ($adminId > 0) {
        $pdo->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$adminId]);
    }
    foreach ([$customerId, $adminId] as $id) {
        if ($id > 0) {
            $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
        }
    }
}
