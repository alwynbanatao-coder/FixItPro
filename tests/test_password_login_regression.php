<?php


require_once __DIR__ . '/test_guard.php';
$sourceRoot = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro-password-login-' . bin2hex(random_bytes(8));
$webRoot = $tempRoot . DIRECTORY_SEPARATOR . 'www';
$includeRoot = $webRoot . DIRECTORY_SEPARATOR . 'includes';
mkdir($includeRoot, 0700, true);

$loginSource = file_get_contents($sourceRoot . DIRECTORY_SEPARATOR . 'login.php');
$mysqlLockoutQuery = 'SELECT COUNT(*) AS failed_count, MIN(attempted_at) AS oldest_attempt FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at >= NOW() - INTERVAL ? MINUTE';
$sqliteLockoutQuery = "SELECT COUNT(*) AS failed_count, MIN(attempted_at) AS oldest_attempt FROM login_attempts WHERE email = ? AND success = 0 AND attempted_at >= datetime(\\'now\\', \\'-\\' || ? || \\' minutes\\')";
if (!is_string($loginSource) || strpos($loginSource, $mysqlLockoutQuery) === false) {
    throw new RuntimeException('Could not identify the MySQL lockout query for the isolated SQLite test adapter.');
}
file_put_contents($webRoot . DIRECTORY_SEPARATOR . 'login.php', str_replace($mysqlLockoutQuery, $sqliteLockoutQuery, $loginSource));

$dbPath = $tempRoot . DIRECTORY_SEPARATOR . 'synthetic.sqlite';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT UNIQUE, password TEXT, role TEXT, is_active INTEGER)');
$db->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, ip_address TEXT, success INTEGER, attempted_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$seed = $db->prepare('INSERT INTO users (id, name, email, password, role, is_active) VALUES (1, ?, ?, ?, ?, 1)');
$seed->execute(['Synthetic Password User', 'password-user@example.invalid', password_hash('SyntheticPassword!', PASSWORD_DEFAULT), 'customer']);
$seed->closeCursor();
unset($seed, $db);

$authStub = <<<'PHP'
<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
define('BASE_URL', '');
define('ROLE_CUSTOMER', 'customer');
define('ROLE_WORKER', 'worker');
define('ROLE_ADMIN', 'admin');
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_MINUTES', 10);
function redirectIfLoggedIn(): void {}
function verifyCsrf(): void {
    if (($_POST['csrf_token'] ?? '') !== 'synthetic-csrf') {
        http_response_code(403);
        exit;
    }
}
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
function verifyTrustedDeviceToken(int $userId): bool { return false; }
function issueTrustedDeviceToken(int $userId): string { return ''; }
function loginUser(array $user): void {
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_role'] = $user['role'];
}
function flash(string $type, string $message): void { $_SESSION['flash'][$type] = $message; }
function getFlash(string $type): ?string {
    $message = $_SESSION['flash'][$type] ?? null;
    unset($_SESSION['flash'][$type]);
    return $message;
}
function csrf(): string { return 'synthetic-csrf'; }
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function svgIcon(string $name, int $size = 16, string $class = ''): string { return ''; }
function redirect(string $path): void { header('Location: ' . $path); exit; }
function sendAppEmail(string $to, string $subject, string $bodyHtml): bool { return true; }
PHP;
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'auth.php', $authStub);
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'mailer.php', "<?php\n");
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'header.php', "<?php echo '<!doctype html><html><body>'; ?>");
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'footer.php', "<?php echo '</body></html>'; ?>");

$router = <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/__test_init') {
    session_start();
    $_SESSION['csrf_token'] = 'synthetic-csrf';
    http_response_code(204);
    exit;
}
if ($path === '/__test_inspect') {
    session_start();
    header('Content-Type: application/json');
    echo json_encode([
        'user_id' => $_SESSION['user_id'] ?? null,
        'user_role' => $_SESSION['user_role'] ?? null,
        'pending_user_id' => $_SESSION['pending_user']['id'] ?? null,
        'otp_mode' => $_SESSION['otp_mode'] ?? null,
    ]);
    exit;
}
if ($path === '/login.php') {
    require __DIR__ . '/login.php';
    exit;
}
http_response_code(404);
PHP;
file_put_contents($webRoot . DIRECTORY_SEPARATOR . 'router.php', $router);

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
};

$serverLog = fopen($tempRoot . DIRECTORY_SEPARATOR . 'server.log', 'ab');
$server = null;
$portSocket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($portSocket === false) throw new RuntimeException('Could not reserve a password-login test port.');
$address = stream_socket_get_name($portSocket, false);
$port = (int)substr(strrchr($address, ':'), 1);
fclose($portSocket);

$request = static function (string $path, string $method = 'GET', array $form = [], string $cookie = '') use ($port): array {
    $headers = [];
    if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
    $content = $method === 'POST' ? http_build_query($form, '', '&', PHP_QUERY_RFC3986) : '';
    if ($method === 'POST') $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $content,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 5,
    ]]);
    $body = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    $location = '';
    $responseCookie = '';
    foreach ($responseHeaders as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $matches)) $status = (int)$matches[1];
        if (stripos($header, 'Location:') === 0) $location = trim(substr($header, 9));
        if (stripos($header, 'Set-Cookie:') === 0 && preg_match('/PHPSESSID=([^;]+)/', $header, $matches)) {
            $responseCookie = 'PHPSESSID=' . $matches[1];
        }
    }
    return ['status' => $status, 'location' => $location, 'body' => $body === false ? '' : $body, 'cookie' => $responseCookie];
};
$stopServer = static function () use (&$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
};

try {
    putenv('TEST_DB_PATH=' . $dbPath);
    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, $webRoot . DIRECTORY_SEPARATOR . 'router.php'],
        [0 => ['pipe', 'r'], 1 => $serverLog, 2 => $serverLog],
        $pipes,
        $webRoot
    );
    if (!is_resource($server)) throw new RuntimeException('Could not start password-login test server.');
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $probeErrno, $probeError, 0.1);
        if ($probe) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) throw new RuntimeException('Password-login test server did not start.');

    $init = $request('/__test_init');
    $assert($init['status'] === 204 && $init['cookie'] !== '', 'Could not initialize a synthetic login session.');
    $valid = $request('/login.php', 'POST', [
        'email' => 'password-user@example.invalid',
        'password' => 'SyntheticPassword!',
        'csrf_token' => 'synthetic-csrf',
    ], $init['cookie']);
    $assert($valid['status'] === 302 && $valid['location'] === '/verify_otp.php', 'Valid password login no longer starts the existing OTP flow: ' . json_encode($valid));
    $validSession = json_decode($request('/__test_inspect', 'GET', [], $init['cookie'])['body'], true, 512, JSON_THROW_ON_ERROR);
    $assert((int)($validSession['pending_user_id'] ?? 0) === 1 && ($validSession['otp_mode'] ?? null) === 'login', 'Password login did not retain the expected pending account and OTP state.');
    $assert(empty($validSession['user_id']), 'Password login established the authenticated session before OTP completion.');

    $wrongInit = $request('/__test_init');
    $wrong = $request('/login.php', 'POST', [
        'email' => 'password-user@example.invalid',
        'password' => 'WrongSyntheticPassword!',
        'csrf_token' => 'synthetic-csrf',
    ], $wrongInit['cookie']);
    $assert($wrong['status'] === 200 && strpos($wrong['body'], 'Invalid email or password.') !== false, 'Invalid password did not preserve the existing safe login failure behavior: ' . json_encode($wrong));
    $wrongSession = json_decode($request('/__test_inspect', 'GET', [], $wrongInit['cookie'])['body'], true, 512, JSON_THROW_ON_ERROR);
    $assert(empty($wrongSession['pending_user_id']) && empty($wrongSession['user_id']), 'Invalid password created OTP or authenticated session state.');

    $stopServer();
    fwrite(STDOUT, "Password login regression tests passed: {$assertions}\n");
} finally {
    $stopServer();
    fclose($serverLog);
    gc_collect_cycles();
    $safePrefix = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'fixitpro-password-login-';
    $resolved = realpath($tempRoot);
    if ($resolved !== false && str_starts_with($resolved, $safePrefix)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($resolved);
    }
}
