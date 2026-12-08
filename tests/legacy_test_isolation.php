<?php
declare(strict_types=1);

/** Private session files shared by CLI children and the loopback test server. */
function legacyTestSessions(string $label): void {
    $dir = getenv('FIXITPRO_TEST_SESSION_DIR');
    $owner = false;
    if (!is_string($dir) || $dir === '') {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fixitpro-' . $label . '-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700) || !is_writable($dir)) throw new RuntimeException('Could not create isolated test sessions.');
        putenv('FIXITPRO_TEST_SESSION_DIR=' . $dir);
        $owner = true;
    }
    $root = realpath(sys_get_temp_dir());
    $actual = realpath($dir);
    if (!$root || !$actual || !str_starts_with($actual, $root . DIRECTORY_SEPARATOR)
        || !str_starts_with(basename($actual), 'fixitpro-' . $label . '-') || !is_writable($actual)) {
        throw new RuntimeException('Unsafe isolated test session path.');
    }
    session_save_path($actual);
    if ($owner) register_shutdown_function(static function () use ($actual): void {
        foreach (glob($actual . DIRECTORY_SEPARATOR . 'sess_*') ?: [] as $file) {
            if (is_file($file) && preg_match('/\Asess_[A-Za-z0-9,-]+\z/', basename($file))) @unlink($file);
        }
        @rmdir($actual);
    });
}

function legacyTestSnapshot(PDO $p): array {
    $out = [];
    foreach ($p->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $hashes = array_map(static fn(array $row): string => hash('sha256', serialize($row)), $p->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC));
        sort($hashes);
        $out[$table] = [count($hashes), hash('sha256', serialize($hashes))];
    }
    return $out;
}

function legacyTestTriggers(PDO $p): array {
    return $p->query("SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME")->fetchAll(PDO::FETCH_ASSOC);
}

/** Delete only rows tied to this run's exact random synthetic account tag. */
function legacyTestCleanup(PDO $p, string $prefix, string $tag, array $before, array $triggers): void {
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test'
        || (int)$p->query('SELECT @@port')->fetchColumn() !== 3307
        || !in_array($prefix, ['travel33', 'isolation35', 'realtime36', 'cash-ack'], true)
        || !preg_match('/\A[a-f0-9]{10}\z/', $tag)) throw new RuntimeException('Unsafe legacy fixture cleanup target.');
    $q = $p->prepare('SELECT id FROM users WHERE email LIKE ?');
    $q->execute([$prefix . '-' . $tag . '-%@example.test']);
    $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) throw new RuntimeException('Synthetic accounts missing; refusing fixture cleanup.');
    $in = implode(',', $ids);
    $bookings = array_map('intval', $p->query("SELECT id FROM bookings WHERE customer_id IN ({$in}) OR worker_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
    $bidList = $bookings ? implode(',', $bookings) : null;
    $profiles = array_map('intval', $p->query("SELECT id FROM worker_profiles WHERE user_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN));
    $profileList = $profiles ? implode(',', $profiles) : null;
    $proofs = $bidList === null ? [] : $p->query("SELECT proof_image FROM bookings WHERE id IN ({$bidList}) AND proof_image IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $p->beginTransaction();
    $p->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        if ($prefix === 'cash-ack') {
            $outbox = $p->prepare('DELETE FROM booking_notification_outbox WHERE dedupe_key LIKE ?');
            foreach ($bookings as $bookingId) {
                $outbox->execute(['booking:' . $bookingId . ':5d:%']);
                $outbox->execute(['booking:' . $bookingId . ':5d-escalation:%']);
            }
        }
        if ($bidList !== null) {
            $tables = $p->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='booking_id' AND TABLE_NAME<>'bookings' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) $p->exec("DELETE FROM `{$table}` WHERE booking_id IN ({$bidList})");
        }
        if ($profileList !== null) {
            $profileRefs = $p->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='worker_profiles' AND TABLE_NAME<>'worker_profiles' ORDER BY TABLE_NAME,COLUMN_NAME")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($profileRefs as $ref) $p->exec("DELETE FROM `{$ref['TABLE_NAME']}` WHERE `{$ref['COLUMN_NAME']}` IN ({$profileList})");
        }
        $refs = $p->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='users' AND TABLE_NAME NOT IN ('users','bookings') ORDER BY TABLE_NAME,COLUMN_NAME")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($refs as $ref) $p->exec("DELETE FROM `{$ref['TABLE_NAME']}` WHERE `{$ref['COLUMN_NAME']}` IN ({$in})");
        if ($bidList !== null) $p->exec("DELETE FROM bookings WHERE id IN ({$bidList})");
        $p->exec("DELETE FROM users WHERE id IN ({$in})");
        $p->exec('SET FOREIGN_KEY_CHECKS=1');
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        $p->exec('SET FOREIGN_KEY_CHECKS=1');
        throw $e;
    }
    $proofRoot = realpath(__DIR__ . '/../assets/uploads/proofs');
    $syntheticProofHash = hash('sha256', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pWQAAAAASUVORK5CYII='));
    $cashAckProofHash = hash('sha256', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    foreach ($proofs as $relative) {
        $file = realpath(__DIR__ . '/../' . $relative);
        if ($prefix === 'cash-ack' && $file === false) continue; // This suite removes its verified proof after completion.
        if (!$proofRoot || !$file || dirname($file) !== $proofRoot
            || (!hash_equals($syntheticProofHash, hash_file('sha256', $file))
                && !($prefix === 'cash-ack' && hash_equals($cashAckProofHash, hash_file('sha256', $file))))) {
            throw new RuntimeException('Synthetic completion proof could not be verified for safe cleanup.');
        }
        if (!unlink($file)) throw new RuntimeException('Synthetic completion proof cleanup failed.');
    }
    $after = legacyTestSnapshot($p);
    if ($after !== $before || legacyTestTriggers($p) !== $triggers) {
        $changed = array_keys(array_filter($after, static fn($value, $table) => $value !== ($before[$table] ?? null), ARRAY_FILTER_USE_BOTH));
        throw new RuntimeException('Legacy fixture restoration differs in: ' . implode(',', $changed)
            . '; triggers=' . (legacyTestTriggers($p) === $triggers ? 'same' : 'changed'));
    }
    echo "PASS: Exact legacy fixture row hashes and trigger fingerprints restored\n";
}
