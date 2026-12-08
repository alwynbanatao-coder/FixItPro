<?php
require_once __DIR__.'/test_guard.php';
if (!preg_match('/\Afixitpro_p1_[a-f0-9]{12}_test\z/', DB_NAME)) {
    throw new RuntimeException('Choose a fresh, dedicated Priority 1 test schema.');
}
require_once __DIR__.'/../includes/db.php';

function priority1Connection(bool $create = false): PDO {
    $server = 'mysql:host='.DB_HOST.';port='.DB_PORT;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    if ($create) {
        $connection = new PDO($server.';charset=utf8mb4', DB_USER, DB_PASS, $options);
        $connection->exec('CREATE DATABASE `'.DB_NAME.'` CHARACTER SET utf8mb4');
    }
    $pdo = new PDO($server.';dbname='.DB_NAME.';charset=utf8mb4', DB_USER, DB_PASS, $options);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== DB_NAME) {
        throw new RuntimeException('Connected to an unexpected database.');
    }
    if ($create) $pdo->exec(file_get_contents(__DIR__.'/../db/install.sql'));
    return $pdo;
}

function priority1Check(bool $passed, string $message): void {
    if (!$passed) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

function priority1User(PDO $pdo, string $role): int {
    $pdo->prepare('INSERT INTO users (name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?,?,1,1,NOW())')
        ->execute(['Synthetic '.$role, bin2hex(random_bytes(10)).'@example.test', 'disabled-fixture-password', $role]);
    return (int)$pdo->lastInsertId();
}

function priority1Spawn(string $script, array $arguments): array {
    $process = proc_open([PHP_BINARY, $script, ...$arguments], [
        0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w'],
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start test process.');
    fclose($pipes[0]);
    return [$process, $pipes];
}

function priority1Session(int $actor): void {
    $sessionPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.DB_NAME;
    if (!is_dir($sessionPath) && !@mkdir($sessionPath,0700) && !is_dir($sessionPath)) {
        throw new RuntimeException('Could not create synthetic session directory.');
    }
    session_start(['save_path'=>$sessionPath, 'use_cookies'=>false, 'cache_limiter'=>'']);
    $_SESSION = ['user_id'=>$actor, 'csrf_token'=>str_repeat('a',64)];
    if (getDB()->query('SELECT DATABASE()')->fetchColumn() !== DB_NAME) throw new RuntimeException('Wrong application database.');
}

function priority1Collect(array $child): string {
    [$process,$pipes] = $child;
    $out = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') {
        throw new RuntimeException('Test subprocess failed.');
    }
    return $out;
}
