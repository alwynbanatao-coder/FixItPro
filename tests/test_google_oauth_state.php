<?php


require_once __DIR__ . '/test_guard.php';
$sourceRoot = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro-google-state-' . bin2hex(random_bytes(8));
$webRoot = $tempRoot . DIRECTORY_SEPARATOR . 'www';
$includeRoot = $webRoot . DIRECTORY_SEPARATOR . 'includes';
mkdir($includeRoot, 0700, true);

foreach (['google_login.php', 'includes/auth.php', 'includes/mailer.php'] as $relativePath) {
    $destination = $webRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    if (!is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0700, true);
    }
    if ($relativePath === 'google_login.php') {
        copy($sourceRoot . DIRECTORY_SEPARATOR . $relativePath, $destination);
    }
}

copy($sourceRoot . '/includes/auth_workflows.php', $includeRoot . '/auth_workflows.php');
copy($sourceRoot . '/includes/customer_declarations.php', $includeRoot . '/customer_declarations.php');
copy($sourceRoot . '/includes/profile_uploads.php', $includeRoot . '/profile_uploads.php');
copy($sourceRoot . '/includes/upload_helper.php', $includeRoot . '/upload_helper.php');
$dbPath = $tempRoot . DIRECTORY_SEPARATOR . 'synthetic_test';
$requestLogPath = $tempRoot . DIRECTORY_SEPARATOR . 'mock-google-requests.log';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT UNIQUE, password TEXT, role TEXT, is_active INTEGER DEFAULT 1, is_verified INTEGER, email_verified_at TEXT NULL, google_subject TEXT UNIQUE)');
$seedUser = $db->prepare('INSERT INTO users (id, name, email, password, role, is_active, is_verified, email_verified_at, google_subject) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)');
$seedUser->execute([1, 'Synthetic Google User', 'google-user@example.invalid', password_hash('SyntheticPassword!', PASSWORD_DEFAULT), 'customer', 1, date('Y-m-d H:i:s'), '123456789']);
$seedUser->execute([2, 'Unlinked Local User', 'local-user@example.invalid', password_hash('LocalPassword!', PASSWORD_DEFAULT), 'customer', 1, date('Y-m-d H:i:s'), null]);
$seedUser->execute([3, 'Suspended Google User', 'suspended-user@example.invalid', password_hash('SuspendedPassword!', PASSWORD_DEFAULT), 'customer', 0, date('Y-m-d H:i:s'), '987654321']);
$seedUser->closeCursor();
unset($seedUser);
$db = null;

$authStub = <<<'PHP'
<?php
require_once __DIR__ . '/auth_workflows.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
define('BASE_URL', '');
define('APP_ENV', 'development');
define('ROLE_CUSTOMER', 'customer');
define('ROLE_WORKER', 'worker');
define('ROLE_ADMIN', 'admin');
define('GOOGLE_CLIENT_ID', 'synthetic-client.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'synthetic-client-secret');
define('GOOGLE_REDIRECT_URI', 'https://canonical.example.invalid/google_login.php');
define('GOOGLE_OAUTH_ENABLED', true);

class RaceInjectingPdo extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (strpos($query, 'INSERT INTO users') === 0 && isset($_SESSION['test_google_race'])) {
            $race = $_SESSION['test_google_race'];
            unset($_SESSION['test_google_race']);
            $concurrentPdo = new PDO('sqlite:' . getenv('TEST_DB_PATH'));
            $concurrentPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $competitor = $concurrentPdo->prepare('INSERT INTO users (name, email, password, role, is_active, is_verified, email_verified_at, google_subject) VALUES (?, ?, ?, ?, 1, 1, ?, ?)');
            $competitor->execute([
                $race['name'],
                $race['email'],
                password_hash('SyntheticRacePassword!', PASSWORD_DEFAULT),
                'customer',
                date('Y-m-d H:i:s'),
                $race['google_subject'],
            ]);
            $competitor->closeCursor();
            unset($competitor, $concurrentPdo);
        }
        return parent::prepare($query, $options);
    }
}

function redirectIfLoggedIn(): void {
    if (!empty($_SESSION['user_id'])) redirect('/customer/dashboard.php');
}
function loginUser(array $user): void {
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_role'] = $user['role'];
}
function flash(string $type, string $message): void { $_SESSION['flash'] = [$type, $message]; }
function redirect(string $path): void { header('Location: ' . $path); exit; }
function redirectToDashboard(): void { redirect('/customer/dashboard.php'); }
function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new RaceInjectingPdo('sqlite:' . getenv('TEST_DB_PATH'));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'));
    }
    return $pdo;
}
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function googleOAuthHttpRequest(string $url, array $options): string|false {
    file_put_contents(getenv('TEST_GOOGLE_REQUEST_LOG'), $url . PHP_EOL, FILE_APPEND | LOCK_EX);
    if ($url === 'https://oauth2.googleapis.com/token') {
        parse_str($options[CURLOPT_POSTFIELDS] ?? '', $tokenRequest);
        return json_encode(['access_token' => $tokenRequest['code'] ?? 'unknown-code'], JSON_THROW_ON_ERROR);
    }
    if ($url === 'https://www.googleapis.com/oauth2/v2/userinfo') {
        $accessToken = '';
        foreach ($options[CURLOPT_HTTPHEADER] ?? [] as $header) {
            if (stripos($header, 'Authorization: Bearer ') === 0) {
                $accessToken = substr($header, strlen('Authorization: Bearer '));
            }
        }
        $profiles = [
            'synthetic-code' => ['id' => '123456789', 'email' => 'google-user@example.invalid', 'verified_email' => true, 'name' => 'Synthetic Google User'],
            'return-email-changed' => ['id' => '123456789', 'email' => 'changed-google@example.invalid', 'verified_email' => true, 'name' => 'Changed Provider Email'],
            'new-registration' => ['id' => '234567890', 'email' => 'new-google-user@example.invalid', 'verified_email' => true, 'name' => 'New Synthetic User'],
            'unverified-email' => ['id' => '456789012', 'email' => 'unverified@example.invalid', 'verified_email' => false],
            'string-false-verification' => ['id' => '456789013', 'email' => 'string-false@example.invalid', 'verified_email' => 'false'],
            'missing-verification' => ['id' => '456789014', 'email' => 'missing-verified@example.invalid'],
            'missing-provider-id' => ['email' => 'missing-id@example.invalid', 'verified_email' => true],
            'malformed-provider-id' => ['id' => ['not-a-string'], 'email' => 'malformed-id@example.invalid', 'verified_email' => true],
            'malformed-email' => ['id' => '456789015', 'email' => 'not-an-email', 'verified_email' => true],
            'unlinked-email-collision' => ['id' => '567890123', 'email' => 'local-user@example.invalid', 'verified_email' => true],
            'provider-email-collision' => ['id' => '123456789', 'email' => 'local-user@example.invalid', 'verified_email' => true],
            'suspended-identity' => ['id' => '987654321', 'email' => 'suspended-user@example.invalid', 'verified_email' => true],
            'otp-delivery-failure' => ['id' => '678901234', 'email' => 'otp-recovery@example.invalid', 'verified_email' => true, 'name' => 'OTP Recovery User'],
            'concurrent-first-time' => ['id' => '789012345', 'email' => 'race-google-user@example.invalid', 'verified_email' => true, 'name' => 'Concurrent Synthetic User'],
        ];
        return json_encode($profiles[$accessToken] ?? [], JSON_THROW_ON_ERROR);
    }
    throw new RuntimeException('Unexpected mocked Google endpoint.');
}
PHP;
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'auth.php', $authStub);
file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'mailer.php', "<?php\nfunction sendAppEmail(string \$to, string \$subject, string \$bodyHtml, bool \$allowFallbackLogging = true): bool { return empty(\$_SESSION['test_mail_failure']); }\n");

$router = <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/__test_inspect') {
    session_start();
    header('Content-Type: application/json');
    echo json_encode([
        'attempt' => $_SESSION['google_oauth_attempt'] ?? null,
        'user_id' => $_SESSION['user_id'] ?? null,
        'otp_mode' => $_SESSION['otp_mode'] ?? null,
        'pending_user_id' => $_SESSION['pending_user']['id'] ?? null,
        'pending_user_email' => $_SESSION['pending_user']['email'] ?? null,
        'flash' => $_SESSION['flash'] ?? null,
    ]);
    exit;
}
if ($path === '/__test_set_race') {
    session_start();
    $_SESSION['test_google_race'] = [
        'name' => 'Concurrent Synthetic User',
        'email' => 'race-google-user@example.invalid',
        'google_subject' => '789012345',
    ];
    http_response_code(204);
    exit;
}
if ($path === '/__test_set_attempt') {
    session_start();
    $attempt = json_decode(file_get_contents('php://input'), true);
    $_SESSION['google_oauth_attempt'] = $attempt;
    http_response_code(204);
    exit;
}
if ($path === '/__test_set_identity') {
    session_start();
    $_SESSION['user_id'] = 9876;
    $_SESSION['user_name'] = 'Existing Synthetic Identity';
    $_SESSION['user_role'] = 'customer';
    http_response_code(204);
    exit;
}
if ($path === '/__test_mail_failure') {
    session_start();
    $_SESSION['test_mail_failure'] = true;
    http_response_code(204);
    exit;
}
if ($path === '/__test_clear_mail_failure') {
    session_start();
    unset($_SESSION['test_mail_failure']);
    http_response_code(204);
    exit;
}
if ($path === '/google_login.php') {
    require __DIR__ . '/google_login.php';
    exit;
}
http_response_code(404);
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
$portSocket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($portSocket === false) {
    throw new RuntimeException('Could not reserve a port for the isolated OAuth test server.');
}
$portAddress = stream_socket_get_name($portSocket, false);
$port = (int)substr(strrchr($portAddress, ':'), 1);
fclose($portSocket);

$request = static function (string $path, array $headers = [], string $cookie = '', ?string $body = null) use ($port): array {
    $headerLines = array_merge(['Host: forged-host.invalid'], $headers);
    if ($cookie !== '') $headerLines[] = 'Cookie: ' . $cookie;
    if ($body !== null) $headerLines[] = 'Content-Type: application/json';
    $context = stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'header' => implode("\r\n", $headerLines),
        'content' => $body ?? '',
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 5,
    ]]);
    $responseBody = file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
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
    return [
        'status' => $status,
        'location' => $location,
        'body' => $responseBody === false ? '' : $responseBody,
        'cookie' => $responseCookie,
    ];
};

$stopServer = static function () use (&$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
        $server = null;
    }
};
$startServer = static function () use ($webRoot, $serverLog, &$server, $port, $dbPath, $requestLogPath): void {
    putenv('TEST_DB_PATH=' . $dbPath);
    putenv('TEST_GOOGLE_REQUEST_LOG=' . $requestLogPath);
    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, $webRoot . DIRECTORY_SEPARATOR . 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a']],
        $pipes,
        $webRoot
    );
    if (!is_resource($server)) throw new RuntimeException('Could not start isolated OAuth test server.');
    fclose($pipes[0]);
    for ($i = 0; $i < 40; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $probeErrno, $probeError, 0.1);
        if ($probe) {
            fclose($probe);
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('Isolated OAuth test server did not start.');
};
$inspect = static function (string $cookie) use ($request): array {
    $result = $request('/__test_inspect', [], $cookie);
    return json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR);
};
$startAttempt = static function () use ($request, $assert, $inspect): array {
    $response = $request('/google_login.php');
    $assert($response['status'] === 302 && $response['cookie'] !== '', 'OAuth initiation did not redirect with a session cookie.');
    $parts = parse_url($response['location']);
    parse_str($parts['query'] ?? '', $query);
    $assert(($parts['host'] ?? '') === 'accounts.google.com', 'OAuth initiation used an unexpected authorization host.');
    $assert(($query['redirect_uri'] ?? '') === 'https://canonical.example.invalid/google_login.php', 'OAuth initiation did not use the canonical callback URI.');
    $assert(is_string($query['state'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $query['state']) === 1, 'Authorization request state was not a 256-bit hex value.');
    $session = $inspect($response['cookie']);
    $assert(
        is_array($session['attempt'] ?? null)
        && ($session['attempt']['state'] ?? null) === $query['state']
        && is_int($session['attempt']['created_at'] ?? null),
        'Generated state was not stored with its issue timestamp in the initiating session.'
    );
    return [$response['cookie'], $query['state']];
};
$mockRequestCount = static function () use ($requestLogPath): int {
    if (!is_file($requestLogPath)) return 0;
    return count(file($requestLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
};
$googleCallback = static function (string $code) use ($startAttempt, $request): array {
    [$cookie, $state] = $startAttempt();
    $response = $request(
        '/google_login.php?code=' . rawurlencode($code) . '&state=' . rawurlencode($state),
        [],
        $cookie
    );
    return [$response['cookie'] ?: $cookie, $state, $response];
};
$fetchUser = static function (string $whereColumn, string $value) use ($dbPath): ?array {
    if (!in_array($whereColumn, ['id', 'email', 'google_subject'], true)) {
        throw new InvalidArgumentException('Unsupported test lookup column.');
    }
    $pdo = new PDO('sqlite:' . $dbPath);
    $stmt = $pdo->prepare("SELECT id, email, role, is_active, google_subject FROM users WHERE {$whereColumn} = ? LIMIT 1");
    $stmt->execute([$value]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $stmt->closeCursor();
    unset($stmt, $pdo);
    return $row;
};

try {
    $startServer();

    [$cookie, $state] = $startAttempt();
    $secondStart = $request('/google_login.php', [], $cookie);
    $secondParts = parse_url($secondStart['location']);
    parse_str($secondParts['query'] ?? '', $secondQuery);
    $newState = $secondQuery['state'] ?? '';
    $assert($newState !== $state && preg_match('/\A[a-f0-9]{64}\z/', $newState) === 1, 'Restarting sign-in did not generate a new state.');
    $newAttempt = $inspect($cookie);
    $assert(($newAttempt['attempt']['state'] ?? null) === $newState, 'Restarting sign-in did not replace the prior session attempt.');

    $beforeInvalidCallbacks = $mockRequestCount();
    $invalidCases = [
        '/google_login.php?code=synthetic-code',
        '/google_login.php?code=synthetic-code&state=',
        '/google_login.php?code=synthetic-code&state[]=bad',
        '/google_login.php?code=synthetic-code&state=malformed',
        '/google_login.php?code=synthetic-code&state=' . str_repeat('a', 64),
    ];
    foreach ($invalidCases as $path) {
        $response = $request($path, [], $cookie);
        $assert($response['status'] === 302 && $response['location'] === '/login.php', 'Invalid callback did not fail safely.');
        $session = $inspect($cookie);
        $assert(($session['attempt']['state'] ?? null) === $newState, 'An invalid callback overwrote or consumed a different valid attempt.');
        $assert(empty($session['user_id']) && empty($session['otp_mode']), 'An invalid callback granted identity or started login OTP.');
    }
    $assert($mockRequestCount() === $beforeInvalidCallbacks, 'An invalid callback made a Google token or user-info request.');

    $expiredState = str_repeat('b', 64);
    $request('/__test_set_attempt', [], $cookie, json_encode([
        'state' => $expiredState,
        'created_at' => time() - 601,
    ], JSON_THROW_ON_ERROR));
    $expired = $request('/google_login.php?code=synthetic-code&state=' . $expiredState, [], $cookie);
    $assert($expired['location'] === '/login.php' && $mockRequestCount() === $beforeInvalidCallbacks, 'Expired state was exchanged.');

    [$otherCookie, $otherState] = $startAttempt();
    $crossSession = $request('/google_login.php?code=synthetic-code&state=' . $otherState, [], $cookie);
    $assert($crossSession['location'] === '/login.php', 'State from another session was accepted.');
    $assert(($inspect($cookie)['attempt']['state'] ?? null) === $expiredState, 'Cross-session callback altered the initiating session attempt.');
    $lostSession = $request('/google_login.php?code=synthetic-code&state=' . $otherState);
    $assert($lostSession['location'] === '/login.php', 'Callback without the initiating session was accepted.');
    $assert($mockRequestCount() === $beforeInvalidCallbacks, 'A cross-session or lost-session callback reached Google.');

    $cancelled = $request('/google_login.php?error=access_denied&state=' . $otherState, [], $otherCookie);
    $assert($cancelled['location'] === '/login.php', 'Valid cancellation did not return safely to login.');
    $assert(($inspect($otherCookie)['attempt'] ?? null) === null, 'Valid cancellation did not consume the matching attempt.');
    $assert($mockRequestCount() === $beforeInvalidCallbacks, 'Cancellation initiated a Google token exchange.');

    [$validCookie, $validState] = $startAttempt();
    $valid = $request('/google_login.php?code=synthetic-code&state=' . $validState, [], $validCookie);
    $validCookie = $valid['cookie'] ?: $validCookie;
    $assert($valid['status'] === 302 && $valid['location'] === '/customer/dashboard.php', 'Verified non-admin callback did not complete sign-in.');
    $assert($mockRequestCount() === $beforeInvalidCallbacks + 2, 'Valid callback did not make the two mocked provider requests.');
    $validSession = $inspect($validCookie);
    $assert(($validSession['attempt'] ?? null) === null, 'Valid callback state was not consumed before provider exchange.');
    $assert(empty($validSession['otp_mode']) && (int)($validSession['user_id'] ?? 0) === 1, 'Verified Google account received redundant OTP or incorrect identity.');
    $countBeforeReplay = $mockRequestCount();
    $replay = $request('/google_login.php?code=synthetic-code&state=' . $validState, [], $validCookie);
    $assert($replay['location'] === '/login.php' && $mockRequestCount() === $countBeforeReplay, 'Consumed callback state was replayed.');
    $afterReplaySession = $inspect($validCookie);
    $assert((int)($afterReplaySession['user_id'] ?? 0) === 1, 'Rejected replay changed the authenticated identity.');

    [$identityCookie, $identityState] = $startAttempt();
    $request('/__test_set_identity', [], $identityCookie);
    $invalidIdentityCallback = $request('/google_login.php?code=synthetic-code&state=' . str_repeat('c', 64), [], $identityCookie);
    $identitySession = $inspect($identityCookie);
    $assert($invalidIdentityCallback['location'] === '/login.php' && (int)$identitySession['user_id'] === 9876, 'Rejected callback changed an existing authenticated identity.');
    $assert($mockRequestCount() === $countBeforeReplay, 'Rejected callback for an authenticated session reached Google.');

    $countBeforeFinalCancel = $mockRequestCount();
    $validCancel = $request('/google_login.php?error=access_denied&state=' . $identityState, [], $identityCookie);
    $assert($validCancel['location'] === '/login.php', 'Valid cancellation with an existing identity was not handled safely.');
    $assert((int)$inspect($identityCookie)['user_id'] === 9876, 'Valid cancellation changed the existing authenticated identity.');
    $assert($mockRequestCount() === $countBeforeFinalCancel, 'Valid cancellation made a provider request.');

    [$changedEmailCookie, , $changedEmailResponse] = $googleCallback('return-email-changed');
    $assert($changedEmailResponse['location'] === '/customer/dashboard.php', 'Returning Google identity was not resolved by stable provider ID.');
    $assert((int)($inspect($changedEmailCookie)['user_id'] ?? 0) === 1, 'Changed provider email attached the identity to a different local account.');
    $assert(($fetchUser('id', '1')['email'] ?? null) === 'google-user@example.invalid', 'Provider email change overwrote the local account email.');

    [$newUserCookie, , $newRegistration] = $googleCallback('new-registration');
    $assert($newRegistration['location'] === '/customer/dashboard.php', 'Provider-verified first-time registration received redundant email OTP.');
    $newUserSession = $inspect($newUserCookie);
    $newUserId = (int)($newUserSession['user_id'] ?? 0);
    $newUser = $fetchUser('id', (string)$newUserId);
    $assert($newUserId > 0 && $newUser !== null, 'New registration did not fetch the account by its generated database ID.');
    $assert(($newUser['google_subject'] ?? null) === '234567890' && ($newUser['role'] ?? null) === 'customer', 'New account has the wrong provider identity or role.');
    $assert((int)($newUserSession['user_id'] ?? 0) === (int)$newUser['id'], 'Authenticated identity does not reference the inserted account ID.');

    [$duplicateSessionCookie, , $duplicateRegistration] = $googleCallback('new-registration');
    $duplicateSession = $inspect($duplicateSessionCookie);
    $assert($duplicateRegistration['location'] === '/customer/dashboard.php', 'A second first-time sign-in did not resolve the existing provider identity.');
    $assert((int)($inspect($duplicateSessionCookie)['user_id'] ?? 0) === $newUserId, 'Repeated first-time callback resolved to the wrong account.');
    $assert(($fetchUser('google_subject', '234567890')['id'] ?? null) == $newUserId, 'Repeated registration created a duplicate provider identity.');

    $invalidProfiles = [
        'unverified-email',
        'string-false-verification',
        'missing-verification',
        'missing-provider-id',
        'malformed-provider-id',
        'malformed-email',
    ];
    foreach ($invalidProfiles as $profileCode) {
        [$invalidProfileCookie, , $invalidProfileResponse] = $googleCallback($profileCode);
        $invalidProfileSession = $inspect($invalidProfileCookie);
        $assert($invalidProfileResponse['location'] === '/login.php', "Invalid provider profile {$profileCode} was accepted.");
        $assert(empty($invalidProfileSession['pending_user_id']) && empty($invalidProfileSession['user_id']), "Invalid provider profile {$profileCode} changed authentication state.");
    }

    [$collisionCookie, , $collisionResponse] = $googleCallback('unlinked-email-collision');
    $collisionSession = $inspect($collisionCookie);
    $assert($collisionResponse['location'] === '/login.php', 'Email collision with an unlinked local user did not fail safely.');
    $assert(strpos((string)($collisionSession['flash'][1] ?? ''), 'not linked') !== false, 'Email collision did not explain that the existing sign-in method is required.');
    $assert(($fetchUser('email', 'local-user@example.invalid')['google_subject'] ?? null) === null, 'Email-only linking attached a Google identity to a local account.');
    $assert($fetchUser('google_subject', '567890123') === null, 'Email collision created a duplicate local account.');

    [$conflictingEmailCookie, , $conflictingEmailResponse] = $googleCallback('provider-email-collision');
    $assert($conflictingEmailResponse['location'] === '/customer/dashboard.php', 'Stored provider identity was not matched independently of a changed/colliding profile email.');
    $assert((int)($inspect($conflictingEmailCookie)['user_id'] ?? 0) === 1, 'Conflicting profile email reassigned a stored provider identity.');
    $assert(($fetchUser('email', 'local-user@example.invalid')['google_subject'] ?? null) === null, 'Provider email collision merged or overwrote the unlinked local account.');

    [$suspendedCookie, , $suspendedResponse] = $googleCallback('suspended-identity');
    $suspendedSession = $inspect($suspendedCookie);
    $assert($suspendedResponse['location'] === '/login.php', 'Suspended account was not rejected.');
    $assert(empty($suspendedSession['pending_user_id']) && empty($suspendedSession['user_id']), 'Suspended account acquired authentication or OTP state.');

    [$mailFailureCookie] = $startAttempt();
    $request('/__test_mail_failure', [], $mailFailureCookie);
    $mailFailureSessionBefore = $inspect($mailFailureCookie);
    $mailFailureState = $mailFailureSessionBefore['attempt']['state'];
    $mailFailureResponse = $request(
        '/google_login.php?code=otp-delivery-failure&state=' . rawurlencode($mailFailureState),
        [],
        $mailFailureCookie
    );
    $mailFailureCookie = $mailFailureResponse['cookie'] ?: $mailFailureCookie;
    $mailFailureSession = $inspect($mailFailureCookie);
    $recoveryUser = $fetchUser('google_subject', '678901234');
    $assert($mailFailureResponse['location'] === '/customer/dashboard.php', 'Provider-verified sign-in unexpectedly depends on OTP email delivery.');
    $assert($recoveryUser !== null && (int)$recoveryUser['is_active'] === 1, 'OTP delivery failure did not preserve a recoverable account.');
    $assert(empty($mailFailureSession['pending_user_id']) && empty($mailFailureSession['otp_mode']) && (int)$mailFailureSession['user_id']===(int)$recoveryUser['id'], 'Provider-verified login established incorrect identity or redundant challenge.');

    $request('/__test_clear_mail_failure', [], $mailFailureCookie);
    [$retryCookie, , $retryResponse] = $googleCallback('otp-delivery-failure');
    $assert($retryResponse['location'] === '/customer/dashboard.php', 'A linked verified account could not repeat Google sign-in.');
    $assert((int)($inspect($retryCookie)['user_id'] ?? 0) === (int)$recoveryUser['id'], 'Returning identity resolved the wrong account.');

    $duplicateIdentityRejected = false;
    $constraintDb = new PDO('sqlite:' . $dbPath);
    try {
        $constraintDb->prepare('INSERT INTO users (name, email, password, role, google_subject) VALUES (?, ?, ?, ?, ?)')
            ->execute(['Duplicate Synthetic User', 'duplicate@example.invalid', 'synthetic-hash', 'customer', '234567890']);
    } catch (PDOException $e) {
        $duplicateIdentityRejected = true;
    }
    $assert($duplicateIdentityRejected, 'Unique provider identity constraint allowed a duplicate Google identity.');
    $constraintDb = null;

    [$raceCookie] = $startAttempt();
    $request('/__test_set_race', [], $raceCookie);
    $raceAttempt = $inspect($raceCookie);
    $raceResponse = $request(
        '/google_login.php?code=concurrent-first-time&state=' . rawurlencode($raceAttempt['attempt']['state']),
        [],
        $raceCookie
    );
    $raceCookie = $raceResponse['cookie'] ?: $raceCookie;
    $raceSession = $inspect($raceCookie);
    $raceUser = $fetchUser('google_subject', '789012345');
    $assert($raceResponse['location'] === '/customer/dashboard.php', 'A competing first-time insert did not resolve to the committed provider identity.');
    $assert($raceUser !== null && (int)($raceSession['user_id'] ?? 0) === (int)$raceUser['id'], 'Concurrent registration race associated the wrong account.');
    $raceCount = new PDO('sqlite:' . $dbPath);
    $raceCountStmt = $raceCount->prepare('SELECT COUNT(*) FROM users WHERE google_subject = ?');
    $raceCountStmt->execute(['789012345']);
    $assert((int)$raceCountStmt->fetchColumn() === 1, 'Competing first-time inserts created duplicate provider identities.');
    $raceCountStmt->closeCursor();
    unset($raceCountStmt, $raceCount);

    $db = new PDO('sqlite:' . $dbPath);
    $assert((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 6, 'Rejected callbacks created accounts or successful registration counts were incorrect.');
    $db = null;
    $stopServer();
    fwrite(STDOUT, "Google OAuth state and identity integration tests passed: {$assertions}\n");
} finally {
    $stopServer();
    fclose($serverLog);
    unset($db);
    gc_collect_cycles();
    // Retain all isolated fixtures; this task prohibits deletion.
}
