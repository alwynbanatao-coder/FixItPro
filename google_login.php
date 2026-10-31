<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';

function startGoogleOtp(array $user): void {
    // Valid trusted device token skips login OTP for customers and workers (admins always need OTP)
    if ($user['role'] !== ROLE_ADMIN && verifyTrustedDeviceToken((int)$user['id'])) {
        loginUser($user);
        flash('success', 'Welcome back, ' . $user['name'] . '!');
        $target = $_SESSION['redirect_after_login'] ?? null;
        unset($_SESSION['redirect_after_login']);
        if ($target) {
            redirect($target);
        }
        redirectToDashboard();
    }

    $_SESSION['pending_user'] = $user;
    $_SESSION['otp_mode'] = 'login';
    $_SESSION['login_otp'] = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $_SESSION['otp_time'] = time();
    $_SESSION['otp_attempts'] = 0;

    // Development may use the configured mail-log fallback; production requires SMTP delivery.
    $otpHtml = '<p>Your FixItPro verification code is <strong>' . e($_SESSION['login_otp']) . '</strong>.</p><p>This code expires in 5 minutes.</p>';
    $otpSent = false;
    try {
        $otpSent = sendAppEmail($user['email'], 'Your FixItPro verification code', $otpHtml, APP_ENV !== 'production');
    } catch (Throwable $e) {
        error_log('Google login OTP delivery failed; the user can restart sign-in.');
    }
    if (!$otpSent) {
        unset(
            $_SESSION['pending_user'],
            $_SESSION['otp_mode'],
            $_SESSION['login_otp'],
            $_SESSION['otp_time'],
            $_SESSION['otp_attempts']
        );
        flash('error', 'Google sign-in could not send a verification code. Your account is safe; please restart Google sign-in or use your existing sign-in method.');
        redirect('/login.php');
    }
    redirect('/verify_otp.php');
}

// Constants from config.php: GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, GOOGLE_REDIRECT_URI
$googleStateLifetimeSeconds = 600;
$isOAuthCallback = array_key_exists('code', $_GET)
    || array_key_exists('error', $_GET)
    || array_key_exists('state', $_GET);

if (!$isOAuthCallback) {
    redirectIfLoggedIn();
    if (!GOOGLE_OAUTH_ENABLED) {
        flash('error', 'Google sign-in is unavailable. Please sign in with your email and password.');
        redirect('/login.php');
    }

    try {
        $state = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        error_log('Google sign-in could not start because secure state generation failed.');
        flash('error', 'Google sign-in could not be started. Please try again or use your email and password.');
        redirect('/login.php');
    }

    $_SESSION['google_oauth_attempt'] = [
        'state' => $state,
        'created_at' => time(),
    ];

    $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => GOOGLE_CLIENT_ID,
        'redirect_uri' => GOOGLE_REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'email profile',
        'access_type' => 'online',
        'prompt' => 'select_account',
        'state' => $state,
    ], '', '&', PHP_QUERY_RFC3986);

    header('Location: ' . $authUrl);
    exit;
}

if (!GOOGLE_OAUTH_ENABLED) {
    flash('error', 'Google sign-in is unavailable. Please sign in with your email and password.');
    redirect('/login.php');
}

$callbackState = $_GET['state'] ?? null;
$attempt = $_SESSION['google_oauth_attempt'] ?? null;
$stateIsValid = is_string($callbackState)
    && preg_match('/\A[a-f0-9]{64}\z/', $callbackState) === 1
    && is_array($attempt)
    && isset($attempt['state'], $attempt['created_at'])
    && is_string($attempt['state'])
    && preg_match('/\A[a-f0-9]{64}\z/', $attempt['state']) === 1
    && is_int($attempt['created_at'])
    && $attempt['created_at'] <= time()
    && time() - $attempt['created_at'] <= $googleStateLifetimeSeconds
    && hash_equals($attempt['state'], $callbackState);

if (!$stateIsValid) {
    flash('error', 'Google sign-in could not be verified. Please restart sign-in or use your email and password.');
    redirect('/login.php');
}

unset($_SESSION['google_oauth_attempt']);

if (array_key_exists('error', $_GET)) {
    flash('info', 'Google sign-in was cancelled or could not be completed. You can try again or use your email and password.');
    redirect('/login.php');
}

$authorizationCode = $_GET['code'] ?? null;
if (!is_string($authorizationCode) || $authorizationCode === '') {
    flash('error', 'Google sign-in could not be completed. Please restart sign-in or use your email and password.');
    redirect('/login.php');
}

$response = googleOAuthHttpRequest('https://oauth2.googleapis.com/token', [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query([
        'code' => $authorizationCode,
        'client_id' => GOOGLE_CLIENT_ID,
        'client_secret' => GOOGLE_CLIENT_SECRET,
        'redirect_uri' => GOOGLE_REDIRECT_URI,
        'grant_type' => 'authorization_code',
    ], '', '&', PHP_QUERY_RFC3986),
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 15,
]);
$tokenData = is_string($response) ? json_decode($response, true) : null;

if (is_array($tokenData) && isset($tokenData['access_token']) && is_string($tokenData['access_token'])) {
    $profileResponse = googleOAuthHttpRequest('https://www.googleapis.com/oauth2/v2/userinfo', [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tokenData['access_token']],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $profileData = is_string($profileResponse) ? json_decode($profileResponse, true) : null;

    $identityIsValid = is_array($profileData)
        && isset($profileData['id'], $profileData['email'], $profileData['verified_email'])
        && is_string($profileData['id'])
        && preg_match('/\A[0-9]{1,255}\z/', $profileData['id']) === 1
        && is_string($profileData['email'])
        && trim($profileData['email']) === $profileData['email']
        && filter_var($profileData['email'], FILTER_VALIDATE_EMAIL) !== false
        && $profileData['verified_email'] === true;

    if ($identityIsValid) {
        $googleSubject = $profileData['id'];
        $email = $profileData['email'];
        $name = isset($profileData['name']) && is_string($profileData['name']) && trim($profileData['name']) !== ''
            ? $profileData['name']
            : 'Google User';
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 100) : substr($name, 0, 100);
        $pdo = getDB();

        $stmt = $pdo->prepare('SELECT * FROM users WHERE google_subject = ? LIMIT 1');
        $stmt->execute([$googleSubject]);
        $user = $stmt->fetch();

        if ($user) {
            if ((int)$user['is_active'] !== 1) {
                flash('error', 'Your account is currently inactive.');
                redirect('/login.php');
            }
            startGoogleOtp($user);
        }

        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            flash('error', 'This Google account is not linked. Please sign in using your existing method.');
            redirect('/login.php');
        }

        try {
            $pdo->beginTransaction();
            $randomPassword = bin2hex(random_bytes(32));
            $hash = password_hash($randomPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('INSERT INTO users (name, email, password, role, is_verified, email_verified_at, google_subject) VALUES (?, ?, ?, ?, 1, NOW(), ?)');
            $stmt->execute([$name, $email, $hash, ROLE_CUSTOMER, $googleSubject]);
            $newUserId = (int)$pdo->lastInsertId();
            if ($newUserId < 1) {
                throw new RuntimeException('Google customer insert did not return a valid user ID.');
            }

            $newUserStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $newUserStmt->execute([$newUserId]);
            $newUser = $newUserStmt->fetch();
            if (
                !$newUser
                || (int)$newUser['id'] !== $newUserId
                || !isset($newUser['google_subject'])
                || !is_string($newUser['google_subject'])
                || !hash_equals($googleSubject, $newUser['google_subject'])
            ) {
                throw new RuntimeException('Google customer insert could not be verified.');
            }
            $pdo->commit();
            startGoogleOtp($newUser);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Google customer registration encountered a database conflict; checking for an existing identity.');
            $stmt = $pdo->prepare('SELECT * FROM users WHERE google_subject = ? LIMIT 1');
            $stmt->execute([$googleSubject]);
            $user = $stmt->fetch();
            if ($user) {
                if ((int)$user['is_active'] !== 1) {
                    flash('error', 'Your account is currently inactive.');
                    redirect('/login.php');
                }
                startGoogleOtp($user);
            }

            $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                flash('error', 'This Google account is not linked. Please sign in using your existing method.');
                redirect('/login.php');
            }

            error_log('Google customer registration failed before authentication could continue.');
            flash('error', 'Google sign-in could not be completed. Please try again or use your existing sign-in method.');
            redirect('/login.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Google customer registration failed before authentication could continue.');
            flash('error', 'Google sign-in could not be completed. Please try again or use your existing sign-in method.');
            redirect('/login.php');
        }
    }
}

flash('error', 'Google sign-in could not be completed. Please try again or use your email and password.');
redirect('/login.php');
