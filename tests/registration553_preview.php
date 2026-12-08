<?php
/** Database-free registration view fixture; no controller, auth or mail bootstrap.
 * Serve only on loopback with PHP's CLI server. All POST/OAuth routes are denied.
 */
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)) {
    http_response_code(403); exit;
}
$root = dirname(__DIR__);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
if (preg_match('~^/assets/(?:css/[a-z-]+\.css|js/identity_capture\.js|uploads/FixitProLogo-removebg-preview\.png)$~D', $path)) {
    $file = $root . $path;
    if (!is_file($file)) { http_response_code(404); exit; }
    header('Content-Type: ' . (str_ends_with($file,'.css') ? 'text/css' : (str_ends_with($file,'.js') ? 'application/javascript' : 'image/png')));
    readfile($file); exit;
}
if (!in_array($path, ['/register.php','/login.php','/verify_otp.php'], true)) { http_response_code(404); exit; }
require_once $root . '/includes/svg_icons.php';
require_once $root . '/includes/upload_helper.php';
define('BASE_URL', '');
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf(): string { return 'synthetic-preview-only'; }
function getFlash(string $key): ?string { return null; }
$selectedRole = ($_GET['role'] ?? '') === 'worker' ? 'worker' : 'customer';
$error = '';
$bookingIntent = null;
$mode = ($_GET['mode'] ?? '') === 'login' ? 'login' : 'register';
$modeLabel = $mode === 'login' ? 'Sign In' : 'Create Account';
$maskedEmail = 's***@example.invalid'; $isDemoForwarded = false;
$MAX_ATTEMPTS = $attemptsLeft = 3; $expired = false; $resendAvailable = false;
$OTP_EXPIRY = 300; $RESEND_COOLDOWN = 60;
$_SESSION = ['otp_time'=>time(), 'otp_resend_count'=>0];
$source = file_get_contents($root . $path);
$start = strpos($source, '$pageTitle =');
if ($start === false) throw new RuntimeException('Registration view marker missing.');
$view = substr($source, $start);
$view = str_replace("include __DIR__ . '/includes/header.php';", '', $view);
$view = str_replace("include __DIR__ . '/includes/footer.php';", '', $view);
$view = str_replace("__DIR__ . '/includes/booking_intent_notice.php'", var_export($root . '/includes/booking_intent_notice.php', true), $view);
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Registration view fixture</title><link rel="stylesheet" href="/assets/css/main.css"><link rel="stylesheet" href="/assets/css/enhancements.css"></head><body>';
eval($view);
echo '</body></html>';
