<?php
require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';

$pdo = getDB();
$pdo->beginTransaction();
try {
    $adminEmail = 'system-check-admin-' . bin2hex(random_bytes(6)) . '@example.test';
    $stmt = $pdo->prepare("
        INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
        VALUES ('Synthetic System Check Admin', ?, ?, 'admin', 1, 1, NOW())
    ");
    $stmt->execute([$adminEmail, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
    $adminId = (int)$pdo->lastInsertId();

    session_id(bin2hex(random_bytes(16)));
    session_start();
    $_SESSION['user_id'] = $adminId;
    $_SESSION['user_role'] = 'admin';
    session_write_close();

    $_SERVER['SCRIPT_NAME'] = '/admin/system_check.php';
    $_SERVER['REQUEST_URI'] = '/admin/system_check.php';
    ob_start();
    include __DIR__ . '/../admin/system_check.php';
    $page = ob_get_clean();

    if (!str_contains($page, 'All required tables and columns are present.')) {
        throw new RuntimeException('System-check page did not report a complete test schema.');
    }
    if (str_contains($page, 'DB_HOST') || str_contains($page, 'DB_NAME') || str_contains($page, 'DB_PASS')
        || str_contains($page, 'PDOException') || str_contains($page, 'C:/xampp')) {
        throw new RuntimeException('System-check page exposed restricted diagnostic details.');
    }

    $presentTables = substr_count($page, '<td>Present</td>');
    $expectedTables = (int)$pdo->query("
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
    ")->fetchColumn();
    if ($presentTables !== $expectedTables) {
        throw new RuntimeException('System-check table rows did not match the installed schema.');
    }

    echo "PASS: System-check page reports {$presentTables} present tables without exposing credentials, paths, or raw errors.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
