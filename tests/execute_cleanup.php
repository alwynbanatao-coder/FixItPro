<?php

require_once __DIR__ . '/test_guard.php';
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI access only.');
}

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';
$pdo = getDB();

echo "=== EXECUTING APPROVED CLEANUP ===\n";

// 1. Revert booking #5 proof_image to NULL
$stmt = $pdo->prepare("UPDATE bookings SET proof_image = NULL WHERE id = 5");
$stmt->execute();
echo "1. Reverted booking #5 proof_image to NULL.\n";

// 2. Delete test messages #7 and #8
$stmt = $pdo->prepare("DELETE FROM messages WHERE id IN (7, 8)");
$stmt->execute();
echo "2. Deleted test messages #7 and #8 (affected: " . $stmt->rowCount() . ").\n";

// 3. Delete test verification #3
$stmt = $pdo->prepare("DELETE FROM worker_verifications WHERE id = 3");
$stmt->execute();
echo "3. Deleted test worker_verification #3 (affected: " . $stmt->rowCount() . ").\n";

// 4. Delete 8 test PNG files from disk
$filesToDelete = [
    __DIR__ . '/../assets/uploads/verifications/45d9a689a103d2eb46f58641e5635ab3.png',
    __DIR__ . '/../assets/uploads/verifications/b7cb5dcb6406e37039191dbb962fb66b.png',
    __DIR__ . '/../assets/uploads/verifications/test_id.png',
    __DIR__ . '/../assets/uploads/portfolio/52943049e7c8cd9011d713e4e2a176e5.png',
    __DIR__ . '/../assets/uploads/portfolio/7e40ca1f32ca476b795a30ea1df00657.png',
    __DIR__ . '/../assets/uploads/proofs/01f5e1811a152b35ce846fb1e5e70064.png',
    __DIR__ . '/../assets/uploads/proofs/1312d0c61475fa00252b767cd1b0d7cc.png',
    __DIR__ . '/../assets/uploads/proofs/test_proof.png'
];

echo "4. Unlinking dummy test PNG files:\n";
foreach ($filesToDelete as $f) {
    if (file_exists($f)) {
        unlink($f);
        echo "   Deleted: " . basename($f) . "\n";
    } else {
        echo "   Already gone: " . basename($f) . "\n";
    }
}

echo "=== CLEANUP COMPLETE ===\n";
