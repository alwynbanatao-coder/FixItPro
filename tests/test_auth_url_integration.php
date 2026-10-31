<?php


require_once __DIR__ . '/test_guard.php';
$sourceRoot = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro-auth-' . bin2hex(random_bytes(8));
$webRoot = $tempRoot . DIRECTORY_SEPARATOR . 'www';
$includeRoot = $webRoot . DIRECTORY_SEPARATOR . 'includes';
mkdir($includeRoot, 0700, true);

$copyFiles = [
    'forgot-password.php',
    'reset-password.php',
    'resend-verification.php',
    'verify-email.php',
    'includes/app_url.php',
];
foreach ($copyFiles as $relativePath) {
    $destination = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    if (!is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0700, true);
    }
    if (!copy($sourceRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath), $destination)) {
        throw new RuntimeException("Could not stage {$relativePath} in the isolated test web root.");
    }
}

$dbPath = $tempRoot . DIRECTORY_SEPARATOR . 'synthetic.sqlite';
$capturePath = $tempRoot . DIRECTORY_SEPARATOR . 'captured-email.json';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT UNIQUE, password TEXT, role TEXT, is_active INTEGER, email_verified_at TEXT NULL)');
$db->exec('CREATE TABLE password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, token_hash TEXT, expires_at TEXT, used INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE email_verifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, token_hash TEXT, expires_at TEXT, used INTEGER NOT NULL DEFAULT 0)');
$db->exec('CREATE TABLE trusted_devices (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, token_hash TEXT)');

$insertUser = $db->prepare('INSERT INTO users (id, name, email, password, role, is_active, email_verified_at) VALUES (?, ?, ?, ?, ?, 1, ?)');
$insertUser->execute([1, 'Synthetic Reset User', 'reset-user@example.invalid', password_hash('OldSyntheticPassword!', PASSWORD_DEFAULT), 'customer', date('Y-m-d H:i:s')]);
$insertUser->execute([2, 'Synthetic Verify User', 'verify-user@example.invalid', password_hash('VerifyPassword!', PASSWORD_DEFAULT), 'customer', null]);
$insertUser->execute([3, 'Unrelated Synthetic User', 'unrelated@example.invalid', password_hash('UnchangedPassword!', PASSWORD_DEFAULT), 'customer', date('Y-m-d H:i:s')]);
$insertUser->closeCursor();
unset($insertUser);
$db = null;

$authStub = <<<'PHP'
<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
define('BASE_URL', getenv('TEST_BASE_URL') ?: '');
define('APP_URL', getenv('TEST_APP_URL') ?: '');
define('APP_ENV', getenv('TEST_APP_ENV') ?: 'production');
function redirectIfLoggedIn(): void {}
function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . getenv('TEST_DB_PATH'));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'));
    }
    return $pdo;
}
function verifyCsrf(): void {
    if (($_POST['csrf_token'] ?? '') !== 'synthetic-csrf') {
        http_response_code(403);
        exit;
    }
}
function csrf(): string { return 'synthetic-csrf'; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function flash(string $type, string $message): void { $_SESSION['flash'] = [$type, $message]; }
function getFlash(string $type): ?string {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash && $flash[0] === $type ? $flash[1] : null;
}
function redirect(string $path): void {
    $prefix = BASE_URL;
    if ($prefix !== '' && str_starts_with($path, $prefix)) {
        header('Location: ' . $path);
    } else {
        header('Location: ' . $prefix . $path);
    }
    exit;
}
function redirectToDashboard(): void { redirect('/customer/dashboard.php'); }
function requireLogin(): void {
    if (empty($_SESSION['user_id'])) {
        http_response_code(401);
        exit;
    }
}
function getCurrentUser(): ?array {
    $stmt = getDB()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
    return $stmt->fetch() ?: null;
}
function revokeTrustedDeviceToken(int $userId): void {
    getDB()->prepare('DELETE FROM trusted_devices WHERE user_id = ?')->execute([$userId]);
}
function isLoggedIn(): bool { return !empty($_SESSION['user_id']); }
PHP;
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'auth.php', $authStub);

$mailerStub = <<<'PHP'
<?php
function sendAppEmail(string $to, string $subject, string $bodyHtml, bool $allowFallbackLogging = true): bool {
    file_put_contents(getenv('TEST_CAPTURE_PATH'), json_encode([
        'to' => $to,
        'subject' => $subject,
        'html' => $bodyHtml,
    ], JSON_THROW_ON_ERROR));
    return ($_SERVER['HTTP_X_TEST_MAIL_FAIL'] ?? '') !== 'yes';
}
PHP;
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'mailer.php', $mailerStub);
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'header.php', "<?php echo '<!doctype html><html><body>'; ?>");
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'footer.php', "<?php echo '</body></html>'; ?>");

$router = <<<'PHP'
<?php
$base = getenv('TEST_BASE_URL') ?: '';
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($requestPath === '/__test_login') {
    session_start();
    $_SESSION['user_id'] = (int)($_GET['user'] ?? 1);
    http_response_code(204);
    exit;
}
if ($base !== '' && str_starts_with($requestPath, $base . '/')) {
    $script = substr($requestPath, strlen($base));
} else {
    $script = $requestPath;
}
$target = __DIR__ . $script;
if (is_file($target) && pathinfo($target, PATHINFO_EXTENSION) === 'php') {
    $_SERVER['SCRIPT_NAME'] = $script;
    require $target;
    exit;
}
return false;
PHP;
file_put_contents($webRoot . DIRECTORY_SEPARATOR . 'router.php', $router);

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$server = null;
$serverLog = fopen($tempRoot . DIRECTORY_SEPARATOR . 'server.log', 'ab');
$serverPortSocket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($serverPortSocket === false) {
    throw new RuntimeException('Could not reserve a port for the isolated PHP test server.');
}
$address = stream_socket_get_name($serverPortSocket, false);
$port = (int)substr(strrchr($address, ':'), 1);
fclose($serverPortSocket);

$request = static function (string $path, string $method = 'GET', array $form = [], array $headers = [], string $cookie = '') use ($port): array {
    $headerLines = array_merge([
        'Host: forged-request-host.invalid',
        'Forwarded: host=forwarded-host.invalid;proto=http',
        'X-Forwarded-Host: forwarded-host.invalid',
    ], $headers);
    if ($cookie !== '') {
        $headerLines[] = 'Cookie: ' . $cookie;
    }
    $content = $method === 'POST' ? http_build_query($form, '', '&', PHP_QUERY_RFC3986) : '';
    if ($method === 'POST') {
        $headerLines[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headerLines),
        'content' => $content,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 5,
    ]]);
    $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    $location = '';
    foreach ($responseHeaders as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $matches)) $status = (int)$matches[1];
        if (stripos($header, 'Location:') === 0) $location = trim(substr($header, 9));
    }
    $setCookie = '';
    foreach ($responseHeaders as $header) {
        if (stripos($header, 'Set-Cookie:') === 0 && preg_match('/PHPSESSID=([^;]+)/', $header, $matches)) {
            $setCookie = 'PHPSESSID=' . $matches[1];
            break;
        }
    }
    return [
        'status' => $status,
        'location' => $location,
        'body' => $body === false ? '' : $body,
        'headers' => $responseHeaders,
        'cookie' => $setCookie,
    ];
};

$parseCapturedUrl = static function (string $expectedPath) use ($capturePath, $assert): array {
    $assert(is_file($capturePath), 'Expected mocked email was not captured outside the web root.');
    $email = json_decode((string)file_get_contents($capturePath), true, 512, JSON_THROW_ON_ERROR);
    if (!preg_match('/href="([^"]*' . preg_quote($expectedPath, '/') . '\?token=[^"]+)"/', $email['html'], $matches)) {
        throw new RuntimeException('Captured email did not contain the expected escaped authentication link.');
    }
    $url = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
    $parts = parse_url($url);
    parse_str($parts['query'] ?? '', $query);
    return [$url, $parts, $query, $email['html']];
};

$stopServer = static function () use (&$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
};

$startServer = static function (string $baseUrl, string $appUrl, string $environment) use (
    $webRoot,
    $serverLog,
    &$server,
    $port
): void {
    putenv('TEST_DB_PATH=' . getenv('TEST_DB_PATH'));
    putenv('TEST_CAPTURE_PATH=' . getenv('TEST_CAPTURE_PATH'));
    putenv('TEST_BASE_URL=' . $baseUrl);
    putenv('TEST_APP_URL=' . $appUrl);
    putenv('TEST_APP_ENV=' . $environment);
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $webRoot . DIRECTORY_SEPARATOR . 'router.php'];
    $server = proc_open($command, [0 => ['pipe', 'r'], 1 => $serverLog, 2 => $serverLog], $pipes, $webRoot);
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start isolated PHP HTTP server.');
    }
    fclose($pipes[0]);
    for ($i = 0; $i < 40; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
        if ($probe) {
            fclose($probe);
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('Isolated PHP HTTP server did not start.');
};

putenv('TEST_DB_PATH=' . $dbPath);
putenv('TEST_CAPTURE_PATH=' . $capturePath);

try {
    $startServer('/Skilledworkers2', 'https://canonical.example.invalid', 'production');
    $base = '/Skilledworkers2';

    $knownResponse = $request($base . '/forgot-password.php', 'POST', ['email' => 'reset-user@example.invalid', 'csrf_token' => 'synthetic-csrf']);
    $assert($knownResponse['status'] === 302 && $knownResponse['location'] === $base . '/forgot-password.php', 'Known-account request did not receive the expected public redirect.');
    [$firstResetUrl, $firstResetParts, $firstResetQuery] = $parseCapturedUrl('reset-password.php');
    $assert($firstResetParts['scheme'] === 'https' && $firstResetParts['host'] === 'canonical.example.invalid', 'Forged request host changed the reset-link origin.');
    $assert($firstResetParts['path'] === $base . '/reset-password.php', 'Subdirectory reset link has an incorrect path.');

    $request($base . '/forgot-password.php', 'POST', ['email' => 'reset-user@example.invalid', 'csrf_token' => 'synthetic-csrf'], [
        'Host: another-forged-host.invalid',
        'Forwarded: host=another-forwarded-host.invalid',
        'X-Forwarded-Host: another-forwarded-host.invalid',
    ]);
    [, $secondResetParts] = $parseCapturedUrl('reset-password.php');
    $assert($secondResetParts['scheme'] === 'https' && $secondResetParts['host'] === 'canonical.example.invalid', 'Forwarded headers changed the reset-link destination.');

    $unknownResponse = $request($base . '/forgot-password.php', 'POST', ['email' => 'missing-user@example.invalid', 'csrf_token' => 'synthetic-csrf']);
    $knownFollowup = $request($base . '/forgot-password.php', 'GET', [], [], $knownResponse['cookie']);
    $unknownFollowup = $request($base . '/forgot-password.php', 'GET', [], [], $unknownResponse['cookie']);
    $assert(
        $knownResponse['status'] === $unknownResponse['status']
        && $knownResponse['location'] === $unknownResponse['location']
        && $knownResponse['body'] === $unknownResponse['body']
        && $knownFollowup['body'] === $unknownFollowup['body']
        && strpos($knownFollowup['body'], "If an account with that email exists") !== false,
        'Known and unknown account responses differ publicly.'
    );
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $resetCountAfterKnownAndUnknown = (int)$db->query('SELECT COUNT(*) FROM password_resets')->fetchColumn();
    $assert($resetCountAfterKnownAndUnknown === 2, 'Unknown account request created reset state.');

    $validToken = $firstResetQuery['token'] ?? '';
    $assert($validToken !== '', 'Captured reset link did not include a token.');
    $validPost = $request($base . '/reset-password.php', 'POST', [
        'token' => $validToken,
        'new_password' => 'NewSyntheticPassword!',
        'confirm_password' => 'NewSyntheticPassword!',
        'csrf_token' => 'synthetic-csrf',
    ]);
    $assert($validPost['status'] === 302 && $validPost['location'] === $base . '/login.php', 'Valid reset did not redirect to sign-in.');

    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $passwords = $db->query('SELECT id, password FROM users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    $assert(!password_verify('OldSyntheticPassword!', $passwords[1]), 'Previous password still verifies after reset.');
    $assert(password_verify('NewSyntheticPassword!', $passwords[1]), 'New password does not verify after reset.');
    $assert(password_verify('UnchangedPassword!', $passwords[3]), 'Unrelated account password changed.');

    $reusedResponse = $request($base . '/reset-password.php', 'POST', [
        'token' => $validToken,
        'new_password' => 'ReusedSyntheticPassword!',
        'confirm_password' => 'ReusedSyntheticPassword!',
        'csrf_token' => 'synthetic-csrf',
    ]);
    $assert(strpos($reusedResponse['body'], 'invalid or expired') !== false, 'A used reset token was accepted again.');
    $assert(password_verify('NewSyntheticPassword!', $passwords[1]), 'Reusing a token changed the account password.');

    $expiredToken = 'synthetic-expired-token';
    $db->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at, used) VALUES (1, ?, ?, 0)')
        ->execute([hash('sha256', $expiredToken), date('Y-m-d H:i:s', time() - 3600)]);
    $expiredResponse = $request($base . '/reset-password.php?token=' . rawurlencode($expiredToken));
    $assert(strpos($expiredResponse['body'], 'invalid or expired') !== false, 'An expired reset token was accepted.');

    $invalidResponse = $request($base . '/reset-password.php', 'POST', [
        'token' => 'synthetic-invalid-token',
        'new_password' => 'InvalidTokenPassword!',
        'confirm_password' => 'InvalidTokenPassword!',
        'csrf_token' => 'synthetic-csrf',
    ]);
    $assert(strpos($invalidResponse['body'], 'invalid or expired') !== false, 'An invalid reset token was accepted.');
    $assert(password_verify('NewSyntheticPassword!', $passwords[1]), 'Invalid token modified the account.');

    $failureResponse = $request($base . '/forgot-password.php', 'POST', ['email' => 'reset-user@example.invalid', 'csrf_token' => 'synthetic-csrf'], ['X-Test-Mail-Fail: yes']);
    $assert($failureResponse['status'] === 302, 'Delivery failure changed the non-enumerating public response.');
    [, , $failedMailQuery] = $parseCapturedUrl('reset-password.php');
    $failedTokenHash = hash('sha256', $failedMailQuery['token'] ?? '');
    $stmt = $db->prepare('SELECT used FROM password_resets WHERE token_hash = ?');
    $stmt->execute([$failedTokenHash]);
    $assert((int)$stmt->fetchColumn() === 1, 'Delivery failure did not invalidate the generated reset token.');
    $stmt->closeCursor();

    $login = $request('/__test_login?user=2');
    $cookie = $login['cookie'];
    $assert($cookie !== '', 'Could not establish synthetic authenticated session for verification resend.');
    $resend = $request($base . '/resend-verification.php', 'POST', ['csrf_token' => 'synthetic-csrf'], [], $cookie);
    $assert($resend['status'] === 302, 'Verification resend did not return its expected redirect.');
    [$verificationUrl, $verificationParts, $verificationQuery] = $parseCapturedUrl('verify-email.php');
    $assert($verificationParts['scheme'] === 'https' && $verificationParts['host'] === 'canonical.example.invalid', 'Forged host changed the verification link.');
    $assert($verificationParts['path'] === $base . '/verify-email.php', 'Verification link has an incorrect subdirectory path.');
    $verifyStmt = $db->prepare('SELECT COUNT(*) FROM email_verifications WHERE user_id = 2 AND token_hash = ? AND used = 0');
    $verifyStmt->execute([hash('sha256', $verificationQuery['token'] ?? '')]);
    $assert((int)$verifyStmt->fetchColumn() === 1, 'Verification token was not stored as an active hash.');
    $assert(strpos($verificationUrl, 'forwarded-host.invalid') === false, 'Verification link included forwarded host data.');
    $verifyStmt->closeCursor();
    $db = null;

    $verificationResult = $request($base . '/verify-email.php?token=' . rawurlencode($verificationQuery['token']));
    $assert($verificationResult['status'] === 302 && $verificationResult['location'] === $base . '/login.php', 'Valid verification token did not complete verification.');
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $verifiedAt = $db->query('SELECT email_verified_at FROM users WHERE id = 2')->fetchColumn();
    $assert($verifiedAt !== false && $verifiedAt !== null, 'Valid verification token did not update the synthetic account.');
    $verificationReuse = $request($base . '/verify-email.php?token=' . rawurlencode($verificationQuery['token']));
    $assert(strpos($verificationReuse['body'], 'invalid or has expired') !== false, 'Used verification token was accepted again.');
    $db = null;

    $stopServer();
    $startServer('/Skilledworkers2', 'http://production.example.invalid', 'production');
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $beforeInvalidConfig = (int)$db->query('SELECT COUNT(*) FROM password_resets')->fetchColumn();
    $invalidConfigKnown = $request('/Skilledworkers2/forgot-password.php', 'POST', ['email' => 'reset-user@example.invalid', 'csrf_token' => 'synthetic-csrf']);
    $invalidConfigUnknown = $request('/Skilledworkers2/forgot-password.php', 'POST', ['email' => 'missing-user@example.invalid', 'csrf_token' => 'synthetic-csrf']);
    $afterInvalidConfig = (int)$db->query('SELECT COUNT(*) FROM password_resets')->fetchColumn();
    $assert($invalidConfigKnown['status'] === 302 && $invalidConfigUnknown['status'] === 302, 'Invalid production URL did not fail safely with the public redirect.');
    $assert($invalidConfigKnown['location'] === $invalidConfigUnknown['location'] && $afterInvalidConfig === $beforeInvalidConfig, 'Invalid APP_URL revealed account existence or created reset state.');

    $stopServer();
    $startServer('', 'https://canonical.example.invalid', 'production');
    $rootResponse = $request('/forgot-password.php', 'POST', ['email' => 'reset-user@example.invalid', 'csrf_token' => 'synthetic-csrf']);
    [$rootResetUrl, $rootParts] = $parseCapturedUrl('reset-password.php');
    $assert($rootResponse['status'] === 302 && $rootParts['path'] === '/reset-password.php', 'Root installation reset URL was incorrect.');
    $assert($rootParts['host'] === 'canonical.example.invalid' && strpos($rootResetUrl, '/Skilledworkers2/Skilledworkers2') === false, 'Root installation path was duplicated.');

    $stopServer();
    fwrite(STDOUT, "Auth URL integration tests passed: {$assertions}\n");
} finally {
    $stopServer();
    fclose($serverLog);
    unset($stmt, $verifyStmt, $db);
    gc_collect_cycles();
    $safePrefix = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'fixitpro-auth-';
    $resolved = realpath($tempRoot);
    if ($resolved !== false && str_starts_with($resolved, $safePrefix)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
                continue;
            }
            $removed = false;
            for ($attempt = 0; $attempt < 10; $attempt++) {
                if (@unlink($item->getPathname())) {
                    $removed = true;
                    break;
                }
                usleep(100000);
            }
            if (!$removed) {
                throw new RuntimeException('Could not remove an isolated authentication test file.');
            }
        }
        rmdir($resolved);
    }
}
