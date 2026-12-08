<?php
/**
 * Move legacy verification and resume uploads to PRIVATE_STORAGE_PATH.
 *
 * Dry-run by default:
 *   php tools/migrate_private_uploads.php
 * Execute migration:
 *   php tools/migrate_private_uploads.php --execute
 *
 * Database paths are intentionally unchanged. Each DB file path remains
 * assets/uploads/{verifications,resumes}/<random filename>.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/config.php';

$execute = in_array('--execute', $argv, true);
$directories = ['verifications', 'resumes'];
$moved = 0;
$skipped = 0;
$failed = 0;

echo $execute
    ? "Executing private upload migration.\n"
    : "Dry run only. Use --execute to move files.\n";

foreach ($directories as $directory) {
    $legacyDir = BASE_PATH . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads'
        . DIRECTORY_SEPARATOR . $directory;
    $privateDir = PRIVATE_STORAGE_PATH . DIRECTORY_SEPARATOR . $directory;

    if (!is_dir($legacyDir)) {
        echo "SKIP: Legacy directory missing: assets/uploads/$directory\n";
        continue;
    }
    if (!is_dir($privateDir) && (!@mkdir($privateDir, 0700, true) || !is_dir($privateDir))) {
        fwrite(STDERR, "FAIL: Cannot create private directory: $privateDir\n");
        ++$failed;
        continue;
    }
    @chmod($privateDir, 0700);

    foreach (new DirectoryIterator($legacyDir) as $entry) {
        if ($entry->isDot() || $entry->isLink() || !$entry->isFile()) continue;
        $filename = $entry->getFilename();
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*\.(jpg|jpeg|png|webp|pdf)$/iD', $filename)) continue;

        $legacyPath = $entry->getPathname();
        $privatePath = $privateDir . DIRECTORY_SEPARATOR . $filename;
        $legacyHash = hash_file('sha256', $legacyPath);
        if (!is_string($legacyHash)) {
            fwrite(STDERR, "FAIL: Cannot hash $legacyPath\n");
            ++$failed;
            continue;
        }

        if (file_exists($privatePath)) {
            $privateHash = hash_file('sha256', $privatePath);
            if (is_string($privateHash) && hash_equals($legacyHash, $privateHash)) {
                echo "SKIP: Already exists with matching content: $filename\n";
                ++$skipped;
                if ($execute && !@unlink($legacyPath)) {
                    fwrite(STDERR, "FAIL: Could not remove verified duplicate: $legacyPath\n");
                    ++$failed;
                }
                continue;
            }
            fwrite(STDERR, "FAIL: Destination collision with different content: $privatePath\n");
            ++$failed;
            continue;
        }

        echo ($execute ? 'MOVE' : 'WOULD MOVE') . ": assets/uploads/$directory/$filename\n";
        if (!$execute) continue;

        if (!@copy($legacyPath, $privatePath)) {
            fwrite(STDERR, "FAIL: Copy failed: $legacyPath\n");
            ++$failed;
            continue;
        }
        @chmod($privatePath, 0600);
        $copiedHash = hash_file('sha256', $privatePath);
        if (!is_string($copiedHash) || !hash_equals($legacyHash, $copiedHash)) {
            @unlink($privatePath);
            fwrite(STDERR, "FAIL: Copy verification failed: $legacyPath\n");
            ++$failed;
            continue;
        }
        if (!@unlink($legacyPath)) {
            fwrite(STDERR, "FAIL: Copied and verified but legacy removal failed: $legacyPath\n");
            ++$failed;
            continue;
        }
        ++$moved;
    }
}

echo "Summary: moved=$moved skipped=$skipped failed=$failed mode=" . ($execute ? 'execute' : 'dry-run') . "\n";
exit($failed > 0 ? 1 : 0);
