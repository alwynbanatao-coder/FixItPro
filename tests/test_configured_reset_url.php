<?php

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/app_url.php';

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$rootUrl = buildTrustedAppUrl('https://example.invalid', '', 'production', 'reset-password.php', ['token' => 'synthetic-token']);
$assert($rootUrl === 'https://example.invalid/reset-password.php?token=synthetic-token', 'Root installation URL is incorrect.');

$subdirectoryUrl = buildTrustedAppUrl('https://example.invalid', '/Skilledworkers2', 'production', 'reset-password.php', ['token' => 'synthetic-token']);
$assert($subdirectoryUrl === 'https://example.invalid/Skilledworkers2/reset-password.php?token=synthetic-token', 'Subdirectory installation URL is incorrect.');

$normalizedSubdirectoryUrl = buildTrustedAppUrl('https://example.invalid', '/Skilledworkers2/', 'production', 'reset-password.php', ['token' => 'synthetic-token']);
$assert($normalizedSubdirectoryUrl === $subdirectoryUrl, 'Application path was duplicated or not normalized.');

$specialToken = 'synthetic token&value';
$encodedTokenUrl = buildTrustedAppUrl('https://example.invalid', '', 'production', 'reset-password.php', ['token' => $specialToken]);
$assert(strpos($encodedTokenUrl, 'token=synthetic%20token%26value') !== false, 'Reset token was not URL encoded.');

$_SERVER['HTTP_HOST'] = 'attacker.invalid';
$_SERVER['HTTP_FORWARDED'] = 'host=attacker.invalid';
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'attacker.invalid';
$assert(
    buildTrustedAppUrl('https://example.invalid', '/Skilledworkers2', 'production', 'reset-password.php', ['token' => 'synthetic-token']) === $subdirectoryUrl,
    'Request host headers changed the configured reset destination.'
);

$assert(
    buildTrustedAppUrl('http://localhost', '/Skilledworkers2', 'development', 'reset-password.php', ['token' => 'synthetic-token'])
        === 'http://localhost/Skilledworkers2/reset-password.php?token=synthetic-token',
    'Explicit local development HTTP was not accepted.'
);

$invalidConfigs = [
    ['', '/Skilledworkers2', 'production'],
    ['http://example.invalid', '/Skilledworkers2', 'production'],
    ['https://example.invalid/Skilledworkers2', '/Skilledworkers2', 'production'],
    ['http://example.invalid', '/Skilledworkers2', 'development'],
    ['javascript://example.invalid', '', 'development'],
];
foreach ($invalidConfigs as [$appUrl, $baseUrl, $environment]) {
    $rejected = false;
    try {
        buildTrustedAppUrl($appUrl, $baseUrl, $environment, 'reset-password.php', ['token' => 'synthetic-token']);
    } catch (InvalidArgumentException $e) {
        $rejected = true;
    }
    $assert($rejected, 'Invalid application URL configuration was accepted.');
}

foreach (['verify-email.php', 'google_login.php'] as $path) {
    $canonicalUrl = buildTrustedAppUrl('https://example.invalid', '/Skilledworkers2', 'production', $path);
    $assert($canonicalUrl === 'https://example.invalid/Skilledworkers2/' . $path, "Canonical {$path} URL is incorrect.");
}
$rootVerificationUrl = buildTrustedAppUrl('https://example.invalid', '', 'production', 'verify-email.php', ['token' => 'synthetic-token']);
$assert($rootVerificationUrl === 'https://example.invalid/verify-email.php?token=synthetic-token', 'Root verification URL is incorrect.');

fwrite(STDOUT, "Configured authentication URL tests passed: {$tests}\n");
