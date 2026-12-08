<?php
declare(strict_types=1);

$pdo = new PDO('mysql:host=127.0.0.1;port=3307;dbname=fixitpro_phase3_test;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// 1. Seed Plumbing Worker with pending cert
$w1 = $pdo->query("SELECT id FROM users WHERE email='plumber.pending@example.test'")->fetchColumn();
if (!$w1) {
    $pdo->prepare('INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, created_at) VALUES ("Pedro Pending Plumber", "plumber.pending@example.test", "hash", "09171112222", "worker", 1, 1, NOW(), NOW())')->execute();
    $w1 = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio, resume_completed_at, safety_pledge_agreed_at) VALUES (?, 450.00, 1, 5, "Certified master plumber with residential repair experience", NOW(), NOW())')->execute([$w1]);
}
$wp1 = (int)$pdo->query("SELECT id FROM worker_profiles WHERE user_id={$w1}")->fetchColumn();
$pdo->prepare('DELETE FROM worker_services WHERE worker_id=? AND category_id=1')->execute([$wp1]);
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at) VALUES (?, 1, "pending_review", "Pipe repairs, drain cleaning, water heater install", "Pipe wrench set, basin wrench, drain auger", NOW())')->execute([$wp1]);
$pdo->prepare('DELETE FROM worker_certifications WHERE worker_id=? AND category_id=1')->execute([$wp1]);
$pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, supervising_license_number, supervision_status, file_path, status, expiry_date, requires_expiry_date) VALUES (?, 1, "TESDA Plumbing NC II", "TESDA", "tesda_nc2", "tesda_plumbing_nc2", "PLUMB-2026-999", "MP-001234", "pending", "assets/uploads/certifications/test_plumb_cert.pdf", "pending", "2028-12-31", 1)')->execute([$wp1]);

// 2. Seed Electrical Worker with pending cert
$w2 = $pdo->query("SELECT id FROM users WHERE email='electrician.pending@example.test'")->fetchColumn();
if (!$w2) {
    $pdo->prepare('INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, created_at) VALUES ("Elena Pending Electrician", "electrician.pending@example.test", "hash", "09173334444", "worker", 1, 1, NOW(), NOW())')->execute();
    $w2 = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio, resume_completed_at, safety_pledge_agreed_at) VALUES (?, 500.00, 1, 4, "Licensed electrical technician for home wiring", NOW(), NOW())')->execute([$w2]);
}
$wp2 = (int)$pdo->query("SELECT id FROM worker_profiles WHERE user_id={$w2}")->fetchColumn();
$pdo->prepare('DELETE FROM worker_services WHERE worker_id=? AND category_id=2')->execute([$wp2]);
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at) VALUES (?, 2, "pending_review", "Lighting installation, breaker panel wiring", "Digital multimeter, wire strippers, insulated tool set", NOW())')->execute([$wp2]);
$pdo->prepare('DELETE FROM worker_certifications WHERE worker_id=? AND category_id=2')->execute([$wp2]);
$pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, supervising_license_number, supervision_status, file_path, status, expiry_date, requires_expiry_date) VALUES (?, 2, "TESDA Electrical Installation & Maintenance NC II", "TESDA", "tesda_nc2", "tesda_eim_nc2", "EIM-2026-777", "PEE-005678", "pending", "assets/uploads/certifications/test_elec_cert.pdf", "pending", "2028-12-31", 1)')->execute([$wp2]);

// 3. Seed HVAC Worker with pending cert
$w3 = $pdo->query("SELECT id FROM users WHERE email='hvac.pending@example.test'")->fetchColumn();
if (!$w3) {
    $pdo->prepare('INSERT INTO users (name, email, password, phone, role, is_active, is_verified, email_verified_at, created_at) VALUES ("Hector Pending HVAC", "hvac.pending@example.test", "hash", "09175556666", "worker", 1, 1, NOW(), NOW())')->execute();
    $w3 = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO worker_profiles (user_id, hourly_rate, minimum_billable_hours, experience_years, bio, resume_completed_at, safety_pledge_agreed_at) VALUES (?, 550.00, 1, 6, "Certified HVAC and refrigeration technician", NOW(), NOW())')->execute([$w3]);
}
$wp3 = (int)$pdo->query("SELECT id FROM worker_profiles WHERE user_id={$w3}")->fetchColumn();
$pdo->prepare('DELETE FROM worker_services WHERE worker_id=? AND category_id=6')->execute([$wp3]);
$pdo->prepare('INSERT INTO worker_services (worker_id, category_id, status, declared_skills, declared_tools, safety_pledged_at) VALUES (?, 6, "pending_review", "AC cleaning, Freon charging, leak testing", "Manifold gauges, vacuum pump, recovery machine, fin comb", NOW())')->execute([$wp3]);
$pdo->prepare('DELETE FROM worker_certifications WHERE worker_id=? AND category_id=6')->execute([$wp3]);
$pdo->prepare('INSERT INTO worker_certifications (worker_id, category_id, cert_name, issuing_body, credential_type, regulatory_scope, certificate_number, environmental_clearance_status, file_path, status, expiry_date, requires_expiry_date) VALUES (?, 6, "TESDA RAC Servicing NC II", "TESDA", "tesda_nc2", "tesda_rac_servicing_nc2", "RAC-2026-555", "pending", "assets/uploads/certifications/test_hvac_cert.pdf", "pending", "2028-12-31", 1)')->execute([$wp3]);

echo "Seeded 3 pending trade credentials (Plumbing, Electrical, HVAC) for preview testing.\n";

