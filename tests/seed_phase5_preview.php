<?php
declare(strict_types=1);

/**
 * Seed script for Phase 5 Playwright UI verification.
 * Prepares consistent workers and services in fixitpro_phase3_test on port 3307.
 */
putenv('DB_NAME=fixitpro_phase3_test');
putenv('DB_PORT=3307');

require_once __DIR__ . '/../includes/config.php';

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_phase3_test;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Safety check
$dbCheck = $pdo->query('SELECT DATABASE() db, @@port port')->fetch();
if ($dbCheck['db'] !== 'fixitpro_phase3_test' || (int)$dbCheck['port'] !== 3307) {
    die("FATAL: safety check failed. Expected fixitpro_phase3_test on port 3307.\n");
}

echo "Seeding Phase 5 preview data into fixitpro_phase3_test...\n";

// 1. Customer
$stmt = $pdo->prepare('SELECT id FROM users WHERE email = "customer.phase5@example.test"');
$stmt->execute();
$custId = (int)$stmt->fetchColumn();
if (!$custId) {
    $pdo->prepare('INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, address, default_barangay, default_landmark, default_lat, default_lng, created_at)
        VALUES ("Corina Customer", "customer.phase5@example.test", "hash", "09193334444", "customer", 1, 0, NOW(), "123 Lacson Street", "Mandalagan", "Near Robinson Place", 10.6840, 122.9560, NOW())')->execute();
}

// 2. Worker 1: Clara Cleaner
$stmt = $pdo->prepare('SELECT id FROM users WHERE email = "cleaner.p5@example.test"');
$stmt->execute();
$u1Id = (int)$stmt->fetchColumn();
if ($u1Id) {
    $wpId = (int)$pdo->query("SELECT id FROM worker_profiles WHERE user_id = {$u1Id}")->fetchColumn();
    $pdo->prepare('DELETE FROM worker_services WHERE worker_id = ?')->execute([$wpId]);
    $pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
        VALUES (?, 3, "eligible", "Deep sanitization, floor scrubbing, window cleaning", "Commercial vacuum, steam mop, squeegee, microfibers", NOW())')->execute([$wpId]);
    $pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at)
        VALUES (?, 7, "eligible", "Lawn maintenance, weeding, bush trimming", "Gas lawn mower, hedge shears, yard rake", NOW())')->execute([$wpId]);
}

// 3. Worker 2: Pablo Plumber
$stmt = $pdo->prepare('SELECT id FROM users WHERE email = "plumber.p5@example.test"');
$stmt->execute();
$u2Id = (int)$stmt->fetchColumn();
if ($u2Id) {
    $wpId = (int)$pdo->query("SELECT id FROM worker_profiles WHERE user_id = {$u2Id}")->fetchColumn();
    $pdo->prepare('DELETE FROM worker_services WHERE worker_id = ?')->execute([$wpId]);
    $pdo->prepare('DELETE FROM worker_certifications WHERE worker_id = ?')->execute([$wpId]);
    $pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, file_path, status, expiry_date, requires_expiry_date)
        VALUES (?, 1, "PRC Licensed Master Plumber", "Professional Regulation Commission", "prc_license", "prc_master_plumber", "LMP-009988", "assets/uploads/certifications/p5_plumb.pdf", "approved", "2028-12-31", 1)')->execute([$wpId]);
    $certId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, approved_cert_id, declared_skills, declared_tools, safety_pledged_at)
        VALUES (?, 1, "eligible", ?, "Pipe fitting, leak diagnosis, drainage installation", "Pipe wrench set, basin wrench, thread sealant, pipe cutter", NOW())')->execute([$wpId, $certId]);
}

echo "Preview seeding complete. Worker u2Id={$u2Id}, Worker u1Id={$u1Id}\n";

