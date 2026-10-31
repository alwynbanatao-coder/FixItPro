<?php


require_once __DIR__ . '/test_guard.php';
$sourceRoot = dirname(__DIR__);
$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro-google-config-' . bin2hex(random_bytes(8));
$includeRoot = $tempRoot . DIRECTORY_SEPARATOR . 'includes';
mkdir($includeRoot, 0700, true);
copy($sourceRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'config.php', $includeRoot . DIRECTORY_SEPARATOR . 'config.php');
copy($sourceRoot . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'app_url.php', $includeRoot . DIRECTORY_SEPARATOR . 'app_url.php');

$runner = <<<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'forged-request-host.invalid';
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'forged-forwarded-host.invalid';
require __DIR__ . '/includes/config.php';
echo json_encode([
    'enabled' => GOOGLE_OAUTH_ENABLED,
    'callback' => defined('GOOGLE_REDIRECT_URI') ? GOOGLE_REDIRECT_URI : null,
]);
PHP;
file_put_contents($tempRoot . DIRECTORY_SEPARATOR . 'run-config.php', $runner);

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException($message);
};

$runConfig = static function (array $settings) use ($tempRoot, $includeRoot): array {
    $lines = [
        "define('SMTP_USERNAME', 'synthetic@example.invalid');",
        "define('SMTP_APP_PASSWORD', 'synthetic-test-password');",
        "define('APP_ENV', " . var_export($settings['environment'] ?? 'production', true) . ');',
        "define('APP_URL', " . var_export($settings['app_url'] ?? 'https://canonical.example.invalid', true) . ');',
        "define('BASE_URL', " . var_export($settings['base_url'] ?? '/Skilledworkers2', true) . ');',
    ];
    if (array_key_exists('google_client_id', $settings)) {
        $lines[] = "define('GOOGLE_CLIENT_ID', " . var_export($settings['google_client_id'], true) . ');';
    }
    if (array_key_exists('google_client_secret', $settings)) {
        $lines[] = "define('GOOGLE_CLIENT_SECRET', " . var_export($settings['google_client_secret'], true) . ');';
    }
    if (array_key_exists('callback', $settings)) {
        $lines[] = "define('GOOGLE_REDIRECT_URI', " . var_export($settings['callback'], true) . ');';
    }
    file_put_contents($includeRoot . DIRECTORY_SEPARATOR . 'config.local.php', "<?php\n" . implode("\n", $lines) . "\n");

    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, $tempRoot . DIRECTORY_SEPARATOR . 'run-config.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $tempRoot
    );
    if (!is_resource($process)) throw new RuntimeException('Could not run isolated configuration check.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) throw new RuntimeException('Configuration check failed: ' . $stderr);
    return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
};

try {
    $clientId = 'synthetic-client.apps.googleusercontent.com';
    $clientSecret = 'synthetic-google-secret';
    $valid = $runConfig(['google_client_id' => $clientId, 'google_client_secret' => $clientSecret]);
    $assert($valid['enabled'] === true, 'Valid synthetic Google configuration was disabled.');
    $assert($valid['callback'] === 'https://canonical.example.invalid/Skilledworkers2/google_login.php', 'Forged host changed the derived Google callback.');

    $missingGoogle = $runConfig([]);
    $assert($missingGoogle['enabled'] === false, 'Google sign-in should be disabled without Google credentials.');
    $assert($missingGoogle['callback'] === 'https://canonical.example.invalid/Skilledworkers2/google_login.php', 'Missing Google credentials changed the canonical callback.');

    $invalidProductionHttp = $runConfig([
        'app_url' => 'http://canonical.example.invalid',
        'google_client_id' => $clientId,
        'google_client_secret' => $clientSecret,
    ]);
    $assert($invalidProductionHttp['enabled'] === false, 'Production HTTP origin should disable Google sign-in.');

    $wrongExplicitCallback = $runConfig([
        'google_client_id' => $clientId,
        'google_client_secret' => $clientSecret,
        'callback' => 'https://attacker.example.invalid/Skilledworkers2/google_login.php',
    ]);
    $assert($wrongExplicitCallback['enabled'] === false, 'Untrusted explicit callback should disable Google sign-in.');

    $rootCallback = $runConfig([
        'base_url' => '',
        'google_client_id' => $clientId,
        'google_client_secret' => $clientSecret,
        'callback' => 'https://canonical.example.invalid/google_login.php',
    ]);
    $assert($rootCallback['enabled'] === true, 'Exact root callback should be accepted.');
    $assert($rootCallback['callback'] === 'https://canonical.example.invalid/google_login.php', 'Root callback path is incorrect.');

    $googleSource = file_get_contents($sourceRoot . DIRECTORY_SEPARATOR . 'google_login.php');
    $assert(
        preg_match_all("/'redirect_uri'\\s*=>\\s*GOOGLE_REDIRECT_URI/", $googleSource) === 2,
        'Authorization and token exchange do not both use the same configured callback constant.'
    );

    fwrite(STDOUT, "Google callback config tests passed: {$assertions}\n");
} finally {
    $safePrefix = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'fixitpro-google-config-';
    $resolved = realpath($tempRoot);
    if ($resolved !== false && str_starts_with($resolved, $safePrefix)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($resolved);
    }
}
