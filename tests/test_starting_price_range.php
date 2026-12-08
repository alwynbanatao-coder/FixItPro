<?php
declare(strict_types=1);
require __DIR__ . '/test_guard.php';
if (session_status() === PHP_SESSION_NONE) session_set_save_handler(fn() => true, fn() => true, fn() => '', fn() => true, fn() => true, fn() => 0);
require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';

$pdo = getDB();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'skilledworker_backupdb_test' || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307) throw new RuntimeException('Test database isolation failed.');
$pdo->exec("SET time_zone='+08:00'");
$manager = new WorkerSpecificServiceManagement($pdo);
$service = $pdo->query("SELECT * FROM service_catalog WHERE service_code='catalog_2026_general_cleaning' AND is_active=1 AND available_for_new_bookings=1")->fetch(PDO::FETCH_ASSOC);
if (!$service || $service['reference_status'] === 'pending_reference') throw new RuntimeException('Current ranged service fixture unavailable.');
$serviceId = (int)$service['id'];
$lower = (string)$service['reference_price_lower'];
$upper = (string)$service['reference_price_upper'];
$unit = (string)$service['reference_price_unit'];
$admin = $worker = $profile = $cert = 0;

function priceCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); echo "PASS: $message\n"; }
function priceReject(callable $action, string $message): void {
    try { $action(); } catch (DomainException $e) { priceCheck(true, $message); return; }
    throw new RuntimeException('Unexpected success: ' . $message);
}

try {
    foreach (['admin', 'worker'] as $role) {
        $pdo->prepare('INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at) VALUES (?,?,?, ?,1,1,NOW())')
            ->execute(['Synthetic Price Range', bin2hex(random_bytes(12)) . '@example.test', 'disabled', $role]);
        if ($role === 'admin') $admin = (int)$pdo->lastInsertId(); else $worker = (int)$pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO worker_profiles(user_id) VALUES (?)')->execute([$worker]);
    $profile = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO worker_certifications(worker_id,category_id,cert_name,file_path,credential_type,status,reviewed_by,reviewed_at,requires_expiry_date,issued_date,expiry_date) VALUES (?,?,'Synthetic cleaning experience','synthetic:no-file','other_unclassified','approved',?,NOW(),1,CURRENT_DATE - INTERVAL 1 DAY,CURRENT_DATE + INTERVAL 1 YEAR)")
        ->execute([$profile, $service['category_id'], $admin]);
    $cert = (int)$pdo->lastInsertId();
    $_SESSION = ['user_id' => $worker, 'user_role' => 'worker'];
    $application = ['starting_price' => $lower, 'starting_price_unit' => $unit, 'evidence_summary' => 'Documented cleaning experience with independent references.', 'credentials' => [$cert]];
    priceReject(fn() => $manager->submit($worker, $serviceId, array_replace($application, ['starting_price' => number_format((float)$lower - 0.01, 2, '.', '')])), 'New application below range rejected');
    priceReject(fn() => $manager->submit($worker, $serviceId, array_replace($application, ['starting_price' => number_format((float)$upper + 0.01, 2, '.', '')])), 'New application above range rejected');
    $manager->submit($worker, $serviceId, $application);
    $_SESSION = ['user_id' => $admin, 'user_role' => 'admin'];
    $manager->review($admin, $profile, $serviceId, 'approved', 'Synthetic experience verified.', [$cert => 'Evidence supports this cleaning service.']);
    $_SESSION = ['user_id' => $worker, 'user_role' => 'worker'];
    $manager->activate($worker, $serviceId, true);
    $read = $pdo->prepare('SELECT approval_status,is_active,starting_price,reviewed_at FROM worker_specific_services WHERE worker_id=? AND service_id=?');
    $read->execute([$profile, $serviceId]);
    $before = $read->fetch(PDO::FETCH_ASSOC);
    $manager->confirmStartingPrice($worker, $serviceId, $upper);
    $read->execute([$profile, $serviceId]);
    $after = $read->fetch(PDO::FETCH_ASSOC);
    priceCheck($after['starting_price'] === $upper && $after['approval_status'] === $before['approval_status'] && $after['is_active'] === $before['is_active'] && $after['reviewed_at'] === $before['reviewed_at'], 'Price-only edit keeps approval and active state');
    priceReject(fn() => $manager->confirmStartingPrice($worker, $serviceId, number_format((float)$lower - 0.01, 2, '.', '')), 'Price-only edit below range rejected');
    priceReject(fn() => $manager->confirmStartingPrice($worker, $serviceId, number_format((float)$upper + 0.01, 2, '.', '')), 'Price-only edit above range rejected');
    $read->execute([$profile, $serviceId]);
    priceCheck($read->fetch(PDO::FETCH_ASSOC)['starting_price'] === $upper, 'Rejected edits leave the saved price unchanged');
    $manager->activate($worker, $serviceId, false);
    $manager->confirmStartingPrice($worker, $serviceId, $lower);
    $read->execute([$profile, $serviceId]);
    priceCheck((int)$read->fetch(PDO::FETCH_ASSOC)['is_active'] === 0, 'Price-only edit does not activate an inactive service');
    $manager->activate($worker, $serviceId, true);
    $_SESSION = ['user_id' => $admin, 'user_role' => 'admin'];
    $manager->reference($admin, $serviceId, [
        'reference_status' => 'preliminary_unvalidated', 'reference_price_lower' => number_format((float)$lower + 100, 2, '.', ''),
        'reference_price_upper' => $upper, 'reference_price_unit' => $unit,
        'reference_source' => 'Synthetic range-change test', 'reference_researched_at' => date('Y-m-d'),
    ]);
    priceCheck(!$manager->eligibility($profile, $serviceId)['eligible'], 'Admin range change blocks an existing out-of-range price');
    $_SESSION = ['user_id' => $worker, 'user_role' => 'worker'];
    $manager->confirmStartingPrice($worker, $serviceId, number_format((float)$lower + 100, 2, '.', ''));
    priceCheck($manager->eligibility($profile, $serviceId)['eligible'], 'Worker can correct price without another qualification review');
    $pdo->prepare("UPDATE worker_certifications SET cert_name='Changed synthetic evidence' WHERE id=?")->execute([$cert]);
    priceReject(fn() => $manager->confirmStartingPrice($worker, $serviceId, $upper), 'Changed qualification evidence blocks price-only edit');
    $pdo->prepare("UPDATE worker_certifications SET cert_name='Synthetic cleaning experience' WHERE id=?")->execute([$cert]);
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($profile) {
        $pdo->prepare('DELETE FROM worker_specific_service_credentials WHERE worker_id=?')->execute([$profile]);
        $pdo->prepare('DELETE FROM worker_specific_services WHERE worker_id=?')->execute([$profile]);
        $pdo->prepare('DELETE FROM worker_certifications WHERE worker_id=?')->execute([$profile]);
        $pdo->prepare('DELETE FROM worker_profiles WHERE id=?')->execute([$profile]);
    }
    if ($admin) $pdo->prepare('DELETE FROM admin_audit_log WHERE admin_id=?')->execute([$admin]);
    foreach ([$worker, $admin] as $id) if ($id) {
        $pdo->prepare('DELETE FROM notifications WHERE user_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    }
    $restore = ['reference_price_lower', 'reference_price_upper', 'reference_price_unit', 'reference_status', 'reference_source', 'reference_source_url', 'reference_researched_at', 'reference_validated_at', 'reference_validation_notes', 'updated_at'];
    $set = implode(',', array_map(static fn($name) => '`' . $name . '`=?', $restore));
    $pdo->prepare('UPDATE service_catalog SET ' . $set . ' WHERE id=?')->execute([...array_map(static fn($name) => $service[$name], $restore), $serviceId]);
}
echo "Starting Price range checks passed; synthetic rows removed.\n";
