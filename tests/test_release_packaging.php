<?php

// Read project filenames only. Build a ZIP from synthetic files in a NEW external
// directory; never run the builder on the real checkout or open local secrets.
require_once dirname(__DIR__) . '/tools/release_filter.php';

$project = dirname(__DIR__);
$checks = 0;
function packagingCheck(bool $condition, string $label): void {
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

try {
    $destination = $argv[1] ?? '';
    $parent = realpath(dirname($destination));
    $projectCanonical = str_replace('\\', '/', realpath($project));
    $parentCanonical = $parent === false ? '' : str_replace('\\', '/', $parent);
    packagingCheck($destination !== '' && $parent !== false
        && basename($destination) !== '.' && basename($destination) !== '..'
        && !file_exists($destination)
        && strcasecmp($parentCanonical, $projectCanonical) !== 0
        && stripos($parentCanonical . '/', $projectCanonical . '/') !== 0,
        'Supply a new directory in an existing parent outside the project.');
    packagingCheck(class_exists(ZipArchive::class), 'PHP zip extension is required.');

    $selected = [];
    $runtime = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isLink() || !$file->isFile()) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($project) + 1));
        if (includeReleaseFile($relative)) {
            $selected[$relative] = true;
        }
        // Cover actual application components and dependency source, not just
        // a hand-picked sample. This never includes or executes application PHP.
        if ((preg_match('#^(?:admin|api|cron|customer|worker|includes)/.*\.php$#', $relative)
                && $relative !== 'includes/config.local.php')
            || preg_match('#^assets/(?:css|js|data|sounds)/#', $relative)
            || preg_match('#^vendor/(?:composer/.*\.php|phpmailer/phpmailer/src/.*\.php)$#', $relative)) {
            $runtime[] = $relative;
        }
    }
    $required = array_unique(array_merge($runtime, [
        'index.php', 'login.php', 'register.php', 'google_login.php', 'chat.php',
        'logout.php', 'verify_otp.php', 'verify-email.php', 'resend-verification.php',
        'forgot-password.php', 'reset-password.php', 'privacy.php', 'terms.php',
        'create_first_admin.php', 'README.md', '.htaccess',
        'composer.json', 'composer.lock', 'vendor/autoload.php',
        'vendor/composer/installed.json', 'vendor/phpmailer/phpmailer/LICENSE',
        'db/install.sql', 'db/.htaccess', 'includes/config.local.example.php',
        'includes/.htaccess', 'storage/.htaccess', 'storage/index.php',
        'assets/uploads/.htaccess', 'assets/uploads/verifications/.htaccess',
        'assets/uploads/FixitProLogo-removebg-preview.png',
    ]));
    foreach ($required as $relative) {
        packagingCheck(isset($selected[$relative]), 'Required runtime file excluded or missing: ' . $relative);
    }
    foreach (array_keys($selected) as $relative) {
        packagingCheck(!preg_match('#(?:^|/)(?:output|dist|tests|docs|tools|\.agents|\.codex|\.impeccable|\.playwright-cli)(?:/|$)#i', $relative),
            'Development artifact selected.');
    }

    packagingCheck(mkdir($destination, 0775), 'Cannot create synthetic fixture directory.');
    $destination = realpath($destination);
    $fixtureRoot = $destination . '/fixture';
    packagingCheck(mkdir($fixtureRoot . '/tools', 0775, true), 'Cannot create synthetic tools directory.');
    foreach (['make_release.php', 'release_filter.php'] as $script) {
        packagingCheck(copy($project . '/tools/' . $script, $fixtureRoot . '/tools/' . $script), 'Cannot copy packaging source.');
    }

    // Known synthetic content only, including deliberately sensitive-looking
    // filenames. No actual configurations, documents, or database files copied.
    $fixtureAllowed = array_values($required);
    $fixtureDenied = [
        '.env', '.env.local', 'nested/.ENV.PRODUCTION',
        'includes/config.local.php', 'config/credentials.json',
        '.agents/skills/tool.exe', '.codex/hooks.json', '.impeccable/state.json',
        '.playwright-cli/snapshot.yml', 'nested/.agents/note.txt',
        'output/playwright/screenshot.png', 'OuTpUt/nested/evidence.json',
        'test-results/report.json', 'fixtures/users.json',
        'assets/uploads/verifications/synthetic-id.pdf',
        'assets/uploads/portfolio/synthetic.jpg', 'storage/private/synthetic.pdf',
        'storage/mail.log', 'sessions/sess_synthetic', 'backup/synthetic.sql',
        'db/demo_seed.sql', 'db/migration.sql', 'old-release.zip',
        'dist/old.manifest.txt', 'test_env.php', 'docs/evidence.md',
    ];
    foreach (array_merge($fixtureAllowed, $fixtureDenied) as $relative) {
        $target = $fixtureRoot . '/' . $relative;
        if (!is_dir(dirname($target))) {
            packagingCheck(mkdir(dirname($target), 0775, true), 'Cannot create fixture subdirectory.');
        }
        packagingCheck(file_put_contents($target, "SYNTHETIC RELEASE TEST FILE\n") !== false,
            'Cannot write synthetic fixture.');
    }

    // Exercise the unchanged CLI entry point in a separate process. Its root
    // and dist resolve under this synthetic fixture, never the real project.
    $process = proc_open([PHP_BINARY, $fixtureRoot . '/tools/make_release.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $fixtureRoot);
    packagingCheck(is_resource($process), 'Cannot start synthetic builder.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    packagingCheck(proc_close($process) === 0 && $stderr === '', 'Synthetic release builder failed.');
    $archives = glob($fixtureRoot . '/dist/*.zip');
    packagingCheck(count($archives) === 1, 'Expected one synthetic archive.');
    $zip = new ZipArchive();
    packagingCheck($zip->open($archives[0], ZipArchive::CHECKCONS) === true, 'ZIP integrity check failed.');
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $entries[] = $name;
        if ($name !== 'RELEASE_MANIFEST.txt') {
            packagingCheck(in_array($name, $fixtureAllowed, true), 'Unexpected archive entry.');
            packagingCheck($zip->getFromIndex($i) === "SYNTHETIC RELEASE TEST FILE\n", 'Fixture content integrity mismatch.');
        }
    }
    foreach ($fixtureAllowed as $relative) {
        packagingCheck(in_array($relative, $entries, true), 'Required fixture missing from ZIP: ' . $relative);
    }
    foreach ($fixtureDenied as $relative) {
        packagingCheck(!in_array($relative, $entries, true), 'Disallowed fixture included in ZIP.');
    }
    packagingCheck(count($entries) === count($fixtureAllowed) + 1, 'Unexpected ZIP entry count.');
    $manifest = $zip->getFromName('RELEASE_MANIFEST.txt');
    $zip->close();
    $manifestPath = substr($archives[0], 0, -4) . '.manifest.txt';
    packagingCheck(file_get_contents($manifestPath) === $manifest, 'Manifest copies differ.');
    foreach ($fixtureAllowed as $relative) {
        packagingCheck(strpos($manifest, "\n" . $relative . "\n") !== false, 'Manifest entry missing.');
    }

    // Only selected runtime/deployment filenames are recorded, never rejected
    // local/private filenames or any actual file contents.
    $selectedNames = array_keys($selected);
    sort($selectedNames, SORT_STRING);
    file_put_contents($destination . '/selected-project-files.json', json_encode($selectedNames, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $result = [
        'checks' => $checks,
        'project_selected_files' => count($selected),
        'required_runtime_files' => count($required),
        'synthetic_zip_entries' => count($entries),
        'synthetic_archive' => str_replace('\\', '/', $archives[0]),
        'archive_sha256' => hash_file('sha256', $archives[0]),
        'actual_project_archive_created' => false,
    ];
    file_put_contents($destination . '/verification.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo 'PASS: ' . $checks . ' packaging checks; ' . count($required)
        . ' actual runtime files retained; synthetic ZIP validated.' . PHP_EOL;
    echo 'Evidence: ' . str_replace('\\', '/', $destination) . PHP_EOL;
} catch (Throwable $error) {
    // Failure messages above contain only public source paths or synthetic data.
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
