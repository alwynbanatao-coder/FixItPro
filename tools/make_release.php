<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("CLI only.\n");
}

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "The PHP zip extension is required to build a release archive.\n");
    exit(1);
}

$root = dirname(__DIR__);
$dist = $root . DIRECTORY_SEPARATOR . 'dist';
if (!is_dir($dist) && !mkdir($dist, 0775, true) && !is_dir($dist)) {
    fwrite(STDERR, "Could not create the dist directory.\n");
    exit(1);
}

$timestamp = date('Ymd-His');
$archivePath = $dist . DIRECTORY_SEPARATOR . 'fixitpro-release-' . $timestamp . '.zip';
$manifestPath = $dist . DIRECTORY_SEPARATOR . 'fixitpro-release-' . $timestamp . '.manifest.txt';
$archiveEntries = [];

function includeReleaseFile(string $relativePath): bool {
    $path = str_replace('\\', '/', $relativePath);
    if (str_starts_with($path, 'storage/')) {
        return in_array($path, ['storage/.htaccess', 'storage/index.php'], true);
    }

    $segments = explode('/', $path);
    $excludedDirectories = ['.git', '.vscode', 'docs', 'dist', 'scratch', 'storage', 'tests', 'tools'];
    foreach ($segments as $segment) {
        if (in_array($segment, $excludedDirectories, true)) {
            return false;
        }
    }

    if ($path === '.env' || preg_match('/\.(?:log|bak|dump|zip|7z|rar)$/i', $path)) {
        return false;
    }
    if ($path === 'database_schema_and_erd.txt') {
        return false;
    }
    if ($path === 'includes/config.local.php') {
        return false;
    }
    if (str_starts_with($path, 'db/') && !in_array($path, ['db/install.sql', 'db/.htaccess'], true)) {
        return false;
    }
    if (str_starts_with($path, 'assets/uploads/')) {
        return basename($path) === '.htaccess'
            || $path === 'assets/uploads/FixitProLogo-removebg-preview.png';
    }
    if (str_ends_with($path, '.md') && $path !== 'README.md') {
        return false;
    }

    return true;
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
);
foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $relativePath = str_replace(
        DIRECTORY_SEPARATOR,
        '/',
        substr($file->getPathname(), strlen($root) + 1)
    );
    if (includeReleaseFile($relativePath)) {
        $archiveEntries[] = $relativePath;
    }
}

sort($archiveEntries, SORT_STRING);
$manifest = "FixItPro release archive manifest\n"
    . "Generated: " . date(DATE_ATOM) . "\n"
    . "Entries: " . count($archiveEntries) . "\n\n"
    . implode("\n", $archiveEntries) . "\n";

$zip = new ZipArchive();
$opened = $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::EXCL);
if ($opened !== true) {
    fwrite(STDERR, "Could not create release archive (ZipArchive code {$opened}).\n");
    exit(1);
}

foreach ($archiveEntries as $relativePath) {
    if (!$zip->addFile($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath), $relativePath)) {
        $zip->close();
        fwrite(STDERR, "Could not add {$relativePath} to the release archive.\n");
        exit(1);
    }
}
if (!$zip->addFromString('RELEASE_MANIFEST.txt', $manifest) || !$zip->close()) {
    fwrite(STDERR, "Could not finalize the release archive.\n");
    exit(1);
}

if (file_put_contents($manifestPath, $manifest, LOCK_EX) === false) {
    fwrite(STDERR, "The release archive was created, but the external manifest could not be written.\n");
    exit(1);
}

echo "Created: " . $archivePath . PHP_EOL;
echo "Manifest: " . $manifestPath . PHP_EOL;
echo "Entries: " . count($archiveEntries) . PHP_EOL;
foreach ($archiveEntries as $entry) {
    echo $entry . PHP_EOL;
}
echo "RELEASE_MANIFEST.txt" . PHP_EOL;
