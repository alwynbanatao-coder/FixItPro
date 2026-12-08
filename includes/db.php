<?php
require_once __DIR__ . '/config.php';

function isAuthorizedAppDatabase(string $dbName): bool {
    $authorized = defined('AUTHORIZED_DATABASES') && is_array(AUTHORIZED_DATABASES)
        ? AUTHORIZED_DATABASES
        : ['skilledworker_backupdb', 'skilledworker_backupdb_test'];
    return in_array($dbName, $authorized, true);
}

function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
        try {
            if (!defined('DB_NAME') || !is_string(DB_NAME) || !isAuthorizedAppDatabase(DB_NAME)) {
                throw new RuntimeException('Unauthorized or missing database configuration.');
            }
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $candidate = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            $actualDb = $candidate->query('SELECT DATABASE()')->fetchColumn();
            if (!is_string($actualDb) || $actualDb !== DB_NAME || !isAuthorizedAppDatabase($actualDb)) {
                $candidate = null;
                throw new RuntimeException('Connected database identity verification failed.');
            }
            $pdo = $candidate;
        } catch (Throwable $e) {
            if (PHP_SAPI === 'cli') {
                throw new RuntimeException('Database connection failed or failed isolation verification.', 0, $e);
            }
            if ($isApi) {
                http_response_code(500);
                header('Content-Type: application/json');
                die(json_encode(['error' => 'Database connection failed. Check the database service and installation.']));
            }
            http_response_code(500);
            die('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>DB Error</title>
<style>body{font-family:system-ui;background:#070B14;color:#F0F6FC;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
.box{background:#161B27;border:1px solid #ef4444;border-radius:12px;padding:2rem;max-width:540px;text-align:center}
h2{color:#ef4444}code{background:#0D1117;padding:.25rem .5rem;border-radius:4px;font-size:.875rem;display:block;margin:.5rem 0;text-align:left}</style></head>
<body><div class="box"><h2 style="display:flex;align-items:center;justify-content:center;gap:.5rem"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:28px;height:28px;vertical-align:middle;display:inline-block;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg> Database Error</h2>
<p>Could not connect to MySQL. Make sure XAMPP MySQL is running and the database exists.</p>
<p>Select the intended database in phpMyAdmin and import <strong>db/install.sql</strong>.</p>
</div></body></html>');
        }
    }
    return $pdo;
}
