<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/svg_icons.php';
require_once __DIR__ . '/auth_workflows.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ── Checks ──────────────────────────────────────────────────
function isLoggedIn(): bool {
    return isset($_SESSION['user_id']);
}

function hasRole(string $role): bool {
    return isLoggedIn() && ($_SESSION['user_role'] ?? null) === $role;
}

// ── Guards ───────────────────────────────────────────────────
function requireLogin(?string $role = null): void {
    $isApi = str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/') 
          || (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));

    if (!isLoggedIn()) {
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Authentication required. Please log in.']);
            exit;
        }
        redirect('/login.php');
    }

    $user = getCurrentUser();
    if (!$user) {
        $_SESSION = [];
        if (session_id()) {
            session_destroy();
        }
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Account deactivated or suspended.']);
            exit;
        }
        flash('error', 'Your account has been deactivated or suspended. Please contact support.');
        redirect('/login.php');
    }

    // Refresh authorization from the database, never from a stale session role.
    $_SESSION['user_role'] = $user['role'];
    if ($role && $user['role'] !== $role) {
        if ($isApi) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Forbidden. Insufficient permissions.']);
            exit;
        }
        redirectToDashboard();
    }
}

function redirectToDashboard(): void {
    $role = $_SESSION['user_role'] ?? '';
    if ($role === ROLE_CUSTOMER) {
        if (!empty($_SESSION['redirect_after_login'])) {
            $dest = safeAuthRedirect($_SESSION['redirect_after_login'], ROLE_CUSTOMER);
            unset($_SESSION['redirect_after_login']);
            if ($dest !== null) redirect($dest);
        }
        if (!empty($_SESSION['pending_booking'])) {
            $pb = $_SESSION['pending_booking'];
            $query = http_build_query(array_filter([
                'worker_id'   => $pb['worker_id'] ?? null,
                'category_id' => $pb['category_id'] ?? null,
            ]));
            redirect('/customer/book.php' . ($query ? '?' . $query : ''));
        }
        redirect('/customer/dashboard.php');
    }

    match ($role) {
        ROLE_WORKER   => redirect('/worker/dashboard.php'),
        ROLE_ADMIN    => redirect('/admin/dashboard.php'),
        default       => redirect('/login.php'),
    };
}

function redirectIfLoggedIn(): void {
    if (isLoggedIn()) {
        $user = getCurrentUser();
        if (!$user) { $_SESSION = []; session_regenerate_id(true); return; }
        $_SESSION['user_role'] = $user['role'];
        redirectToDashboard();
    }
}

// ── Current User ─────────────────────────────────────────────
function getCurrentUser(): ?array {
    if (!isLoggedIn()) return null;
    static $cached = false;
    if ($cached !== false) return $cached;
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
    $stmt->execute([$_SESSION['user_id']]);
    $cached = $stmt->fetch() ?: null;
    $credentialStamp = $_SESSION['auth_credential_stamp'] ?? null;
    if ($cached && $credentialStamp !== null && (!is_string($credentialStamp)
        || !hash_equals($credentialStamp, hash('sha256', (string)$cached['password'])))) {
        $cached = null;
    }
    return $cached;
}

function getCurrentWorkerProfile(): ?array {
    if (!hasRole(ROLE_WORKER)) return null;
    $pdo = getDB();
    $stmt = $pdo->prepare('SELECT * FROM worker_profiles WHERE user_id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch() ?: null;
}

// ── Login / Logout ───────────────────────────────────────────
function loginUser(array $user): void {
    clearAuthChallenge();
    unset($_SESSION['csrf_token']);
    session_regenerate_id(true);
    $_SESSION['user_id']   = $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['auth_credential_stamp'] = hash('sha256', (string)$user['password']);
}

function logoutUser(): void {
    if (isset($_SESSION['user_id'])) {
        revokeTrustedDeviceToken((int)$_SESSION['user_id']);
    } else {
        revokeTrustedDeviceToken();
    }
    session_unset();
    session_destroy();
    redirect('/login.php');
}

function googleOAuthHttpRequest(string $url, array $options): string|false {
    $ch = curl_init($url);
    if ($ch === false) {
        return false;
    }
    curl_setopt_array($ch, $options);
    $response = curl_exec($ch);
    curl_close($ch);
    return $response;
}

// ── Trusted Device Token Helpers ─────────────────────────────
function issueTrustedDeviceToken(int $userId): string {
    $pdo = getDB();
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
    $expiresAt = date('Y-m-d H:i:s', time() + (30 * 86400));

    $stmt = $pdo->prepare("INSERT INTO trusted_devices (user_id, token_hash, user_agent, expires_at) VALUES (?, ?, ?, ?)");
    $stmt->execute([$userId, $tokenHash, $userAgent, $expiresAt]);

    $_COOKIE['fixitpro_trusted_device'] = $rawToken;

    if (!headers_sent()) {
        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
        setcookie('fixitpro_trusted_device', $rawToken, [
            'expires'  => time() + (30 * 86400),
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }

    return $rawToken;
}

function verifyTrustedDeviceToken(int $userId): bool {
    $pdo = getDB();
    $uStmt = $pdo->prepare("SELECT role, is_active FROM users WHERE id = ?");
    $uStmt->execute([$userId]);
    $user = $uStmt->fetch();
    if (!$user || $user['role'] === ROLE_ADMIN || empty($user['is_active'])) {
        return false;
    }

    $rawToken = $_COOKIE['fixitpro_trusted_device'] ?? '';
    if (!$rawToken) {
        return false;
    }

    $tokenHash = hash('sha256', $rawToken);
    $stmt = $pdo->prepare("SELECT id, user_agent, expires_at FROM trusted_devices WHERE user_id = ? AND token_hash = ? AND expires_at > NOW()");
    $stmt->execute([$userId, $tokenHash]);
    $device = $stmt->fetch();

    if ($device) {
        $currentUA = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
        if (!empty($device['user_agent']) && $currentUA !== '' && $device['user_agent'] !== $currentUA) {
            return false;
        }

        $newExpiry = date('Y-m-d H:i:s', time() + (30 * 86400));
        $pdo->prepare("UPDATE trusted_devices SET expires_at = ? WHERE id = ?")->execute([$newExpiry, $device['id']]);
        return true;
    }

    return false;
}

function revokeTrustedDeviceToken(?int $userId = null): void {
    $pdo = getDB();
    if ($userId !== null) {
        $pdo->prepare("UPDATE trusted_devices SET expires_at=LEAST(expires_at,NOW()) WHERE user_id = ?")->execute([$userId]);
    } elseif (!empty($_COOKIE['fixitpro_trusted_device'])) {
        $tokenHash = hash('sha256', $_COOKIE['fixitpro_trusted_device']);
        $pdo->prepare("UPDATE trusted_devices SET expires_at=LEAST(expires_at,NOW()) WHERE token_hash = ?")->execute([$tokenHash]);
    }

    unset($_COOKIE['fixitpro_trusted_device']);

    if (!headers_sent()) {
        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
        setcookie('fixitpro_trusted_device', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
}

// ── Helpers ──────────────────────────────────────────────────
function redirect(string $path): void {
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        header('Location: ' . $path);
        exit;
    }
    if (str_starts_with($path, BASE_URL)) {
        header('Location: ' . $path);
        exit;
    }
    header('Location: ' . BASE_URL . $path);
    exit;
}

function e(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

function jsonResponse(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function csrf(): string {
    if (!is_string($_SESSION['csrf_token'] ?? null) || $_SESSION['csrf_token'] === '') {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfToken(): string {
    return csrf();
}

function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!isValidCsrfToken($token)) {
        http_response_code(403);
        die('CSRF token mismatch.');
    }
}

/**
 * Verify CSRF token passed via GET parameter (?csrf=TOKEN).
 * Used for link-based actions (toggle availability, verify user, etc.)
 */
function verifyCsrfGet(): void {
    $token = $_GET['csrf'] ?? '';
    if (!isValidCsrfToken($token)) {
        http_response_code(403);
        die('Invalid CSRF token.');
    }
}

/** Fail closed for missing, malformed, or empty request/session tokens. */
function isValidCsrfToken(mixed $token): bool {
    $expected = $_SESSION['csrf_token'] ?? null;
    return is_string($expected) && $expected !== ''
        && is_string($token) && $token !== ''
        && hash_equals($expected, $token);
}

function flash(string $key, string $message): void {
    $_SESSION['flash'][$key] = $message;
}

function getFlash(string $key): ?string {
    $msg = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $msg;
}
