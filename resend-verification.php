<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/app_url.php';
requireLogin();

$pdo = getDB();
$user = getCurrentUser();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $location = $_SERVER['HTTP_REFERER'] ?? BASE_URL . '/customer/dashboard.php';
    if (!str_starts_with($location, 'http://') && !str_starts_with($location, 'https://')) {
        $location = BASE_URL . '/customer/dashboard.php';
    }
    redirect('/customer/dashboard.php');
}

verifyCsrf();

if (!$user || !empty($user['email_verified_at'])) {
    flash('info', 'Your email is already verified.');
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer && (str_starts_with($referer, BASE_URL . '/') || str_starts_with($referer, 'http://localhost/Skilledworkers2/') || str_starts_with($referer, 'http://127.0.0.1/Skilledworkers2/'))) {
        header('Location: ' . $referer);
        exit;
    }
    redirectToDashboard();
}

$token = bin2hex(random_bytes(32));
$tokenHash = hash('sha256', $token);
try {
    $verificationUrl = buildTrustedAppUrl(
        defined('APP_URL') ? APP_URL : '',
        BASE_URL,
        APP_ENV,
        'verify-email.php',
        ['token' => $token]
    );
} catch (Throwable $e) {
    error_log('Verification email not sent: canonical application URL configuration is missing or invalid.');
    flash('error', 'We could not prepare a verification email right now. Please try again later.');
    redirectToDashboard();
}

$expiresAt = date('Y-m-d H:i:s', strtotime('+24 hours'));
$pdo->prepare('UPDATE email_verifications SET used = 1 WHERE user_id = ? AND used = 0 AND expires_at > NOW()')->execute([$user['id']]);
$pdo->prepare('INSERT INTO email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, ?)')->execute([$user['id'], $tokenHash, $expiresAt]);

$subject = 'Verify your FixItPro email address';
$bodyHtml = "<p>Hi " . e($user['name']) . ",</p>"
          . "<p>Please verify your email address to complete your FixItPro account setup:</p>"
          . "<p><a href=\"" . e($verificationUrl) . "\" style=\"display:inline-block;padding:10px 20px;background:#EA580C;color:#fff;text-decoration:none;border-radius:6px;font-weight:600;\">Verify Email Address</a></p>"
          . "<p style=\"font-size:0.875rem;color:#666;\">Or copy and paste this link in your browser:<br><a href=\"" . e($verificationUrl) . "\">" . e($verificationUrl) . "</a></p>"
          . "<p style=\"font-size:0.875rem;color:#999;\">This link expires in 24 hours.</p>";
try {
    $emailSent = sendAppEmail($user['email'], $subject, $bodyHtml, false);
} catch (Throwable $e) {
    $emailSent = false;
}

if (!$emailSent) {
    $pdo->prepare('UPDATE email_verifications SET used = 1 WHERE user_id = ? AND token_hash = ? AND used = 0')
        ->execute([$user['id'], $tokenHash]);
    error_log('Verification email delivery failed; the account can request another email.');
    flash('error', 'We could not deliver the verification email. Please try again later.');
} else {
    flash('success', 'Verification email sent — check your inbox.');
}
$referer = $_SERVER['HTTP_REFERER'] ?? '';
if ($referer && (str_starts_with($referer, BASE_URL . '/') || str_starts_with($referer, 'http://localhost/Skilledworkers2/') || str_starts_with($referer, 'http://127.0.0.1/Skilledworkers2/'))) {
    header('Location: ' . $referer);
    exit;
}
redirectToDashboard();
