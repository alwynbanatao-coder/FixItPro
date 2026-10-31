<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("CLI only.\n");
}

require_once __DIR__ . '/includes/db.php';

function promptInput(string $label): string {
    fwrite(STDOUT, $label);
    $value = fgets(STDIN);
    return $value === false ? '' : trim($value);
}

function readAdminPassword(): string {
    fwrite(STDOUT, "Admin password: ");
    $password = fgets(STDIN);
    fwrite(STDOUT, PHP_EOL);
    return $password === false ? '' : rtrim($password, "\r\n");
}

try {
    $name = promptInput('Admin name: ');
    $email = strtolower(promptInput('Admin email: '));
    $password = readAdminPassword();
    $confirmation = readAdminPassword();

    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('A name and valid email address are required.');
    }
    if (strlen($password) < 8 || !hash_equals($password, $confirmation)) {
        throw new InvalidArgumentException('Passwords must be at least 8 characters and match.');
    }

    $pdo = getDB();
    $pdo->beginTransaction();
    try {
        $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
        if ($adminCount !== 0) {
            throw new RuntimeException('An administrator already exists; refusing to create another first admin.');
        }

        $stmt = $pdo->prepare("
            INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at)
            VALUES (?, ?, ?, 'admin', 1, 1, NOW())
        ");
        $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    fwrite(STDOUT, "First administrator created successfully.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
} finally {
    if (isset($password)) {
        $password = '';
    }
    if (isset($confirmation)) {
        $confirmation = '';
    }
}
