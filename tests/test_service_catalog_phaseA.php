<?php
declare(strict_types=1);

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/service_area.php';
require_once __DIR__ . '/../db/migration_20261204_01_approved_service_catalog.php';
require_once __DIR__ . '/../includes/classes/SpecificServiceDiscovery.php';
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';

$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
if (($identity['db'] ?? null) !== 'skilledworker_backupdb_test' || (int)($identity['port'] ?? 0) !== 3307) {
    throw new RuntimeException('Isolation failure: Phase A test requires skilledworker_backupdb_test on port 3307.');
}

$checks = 0;
function phaseACheck(bool $ok, string $message): void {
    global $checks;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    ++$checks;
    echo 'PASS: ' . $message . PHP_EOL;
}

function phaseARowHash(PDO $pdo, string $table): array {
    $escaped = str_replace('`', '``', $table);
    $rows = $pdo->query('SELECT * FROM `' . $escaped . '`')->fetchAll(PDO::FETCH_ASSOC);
    $hashes = array_map(static fn(array $row): string => hash('sha256', serialize($row)), $rows);
    sort($hashes);
    return ['count'=>count($rows),'hash'=>hash('sha256', serialize($hashes))];
}

function phaseAUnaffectedTables(PDO $pdo): array {
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $snapshots = [];
    foreach ($tables as $table) {
        if (in_array($table, ['categories','schema_migrations','service_catalog'], true)) {
            continue;
        }
        $snapshots[$table] = phaseARowHash($pdo, (string)$table);
    }
    return $snapshots;
}

$beforeCatalog = $pdo->query('SELECT * FROM service_catalog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$beforeNewServices = (int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE service_code LIKE 'catalog_2026_%'")->fetchColumn();
$legacyMode = count($beforeCatalog) === 28 && $beforeNewServices === 0;
$alreadyCurrentMode = $beforeNewServices === 25;
if (!$legacyMode && !$alreadyCurrentMode) {
    throw new RuntimeException('Expected either the verified 28-service legacy catalog or the complete 25-service Phase A catalog.');
}
$beforeCategories = $pdo->query('SELECT * FROM categories ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$beforeUnchangedRows = phaseAUnaffectedTables($pdo);
$beforeEligibility = $pdo->query('SELECT * FROM worker_specific_service_eligibility ORDER BY worker_id,service_id')->fetchAll(PDO::FETCH_ASSOC);

$migrationResult = applyPhaseAApprovedServiceCatalog($pdo);
phaseACheck($legacyMode
    ? in_array($migrationResult, ['applied','already_current'], true)
    : in_array($migrationResult, ['already_applied','already_current'], true),
    'Versioned catalog migration applied or verified against the authorized isolated database');
phaseACheck(phaseAUnaffectedTables($pdo) === $beforeUnchangedRows, 'Booking, quotation, worker qualification and other non-catalog table rows are unchanged');

$afterCatalog = $pdo->query('SELECT * FROM service_catalog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$afterByCode = [];
foreach ($afterCatalog as $row) {
    $afterByCode[$row['service_code']] = $row;
}
foreach ($beforeCatalog as $beforeRow) {
    $afterRow = $afterByCode[$beforeRow['service_code']] ?? null;
    $original = $beforeRow;
    unset($original['available_for_new_bookings']);
    if ($afterRow !== null) {
        $current = $afterRow;
        unset($current['available_for_new_bookings']);
        if (isset(phaseAOldCatalogCategories()[$beforeRow['service_code']])) {
            phaseACheck($current === $original
                && (int)$afterRow['id'] === (int)$beforeRow['id']
                && (int)$afterRow['available_for_new_bookings'] === 0,
                'Historical service preserved and retired from new discovery: ' . $beforeRow['service_code']);
        }
    } else {
        throw new RuntimeException('Historical service disappeared: ' . $beforeRow['service_code']);
    }
}

$afterCategories = $pdo->query('SELECT * FROM categories ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
foreach ($beforeCategories as $index=>$beforeCategory) {
    $afterCategory = $afterCategories[$index] ?? null;
    if ($legacyMode && (int)$beforeCategory['id'] === 6) {
        $beforeCategory['name'] = 'Refrigeration & Air Conditioning';
    }
    phaseACheck($afterCategory === $beforeCategory, 'Category record preserved with only the approved category name updated: ' . ($afterCategory['id'] ?? 'missing'));
}
phaseACheck((int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE service_code LIKE 'catalog_2026_%'")->fetchColumn() === 25,
    'Exactly 25 approved specific services are present');
phaseACheck(phaseACurrentCatalogMatches($pdo, phaseAApprovedCatalog()), 'All 25 catalog records match approved qualifications, scope and advisory references');
phaseACheck((int)$pdo->query('SELECT COUNT(*) FROM service_catalog WHERE available_for_new_bookings=1 AND is_active=1')->fetchColumn() === 25
    && (int)$pdo->query('SELECT COUNT(*) FROM service_catalog WHERE available_for_new_bookings=1 AND is_active<>1')->fetchColumn() === 0,
    'Only the 25 active approved services are available for new bookings');
phaseACheck((int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='technical_competency' AND available_for_new_bookings=1")->fetchColumn() === 19
    && (int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='practical_experience' AND available_for_new_bookings=1")->fetchColumn() === 6,
    'Approved qualification distribution is 19 technical competency and 6 practical experience');
phaseACheck((int)$pdo->query("SELECT COUNT(*) FROM service_catalog WHERE qualification_class='professional_authorization' AND available_for_new_bookings=1")->fetchColumn() === 0,
    'No current service is classified as professional authorization');
phaseACheck((int)$pdo->query("SELECT COUNT(*) FROM categories WHERE name='Refrigeration & Air Conditioning'")->fetchColumn() === 1,
    'Existing category 6 now uses the approved RAC name without changing its ID');
try {
    $legacyServiceId = (int)$pdo->query("SELECT id FROM service_catalog WHERE service_code='furniture_assembly'")->fetchColumn();
    SpecificServiceDiscovery::search($pdo, ['services'=>(string)$legacyServiceId], BACOLOD_LAT, BACOLOD_LNG);
    phaseACheck(false, 'Retired service cannot be selected in new customer discovery');
} catch (DomainException $e) {
    phaseACheck($e->getMessage() === 'One or more selected services are unavailable.',
        'Retired service cannot be selected in new customer discovery');
}
$currentServiceId = (int)$pdo->query("SELECT id FROM service_catalog WHERE service_code='catalog_2026_furniture_assembly'")->fetchColumn();
$currentDiscovery = SpecificServiceDiscovery::search($pdo, ['services'=>(string)$currentServiceId], BACOLOD_LAT, BACOLOD_LNG);
phaseACheck($currentDiscovery['selected_services'] === [$currentServiceId],
    'Current catalog service remains selectable in customer discovery');
$oldPhase3bFlag = getenv('FIXITPRO_PHASE3B_TEST');
$oldSession = $_SESSION ?? null;
$legacyRequestRejected = false;
$pdo->beginTransaction();
try {
    $syntheticEmail = bin2hex(random_bytes(12)) . '@example.test';
    $pdo->prepare("INSERT INTO users(name,email,password,role,is_active,is_verified,email_verified_at)
        VALUES ('Synthetic Phase A Customer',?,'unusable','customer',1,1,NOW())")->execute([$syntheticEmail]);
    $syntheticCustomerId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customer_declarations(user_id,policy_version,declared_at) VALUES (?,'phase-a-test',NOW())")
        ->execute([$syntheticCustomerId]);
    $_SESSION = ['user_id'=>$syntheticCustomerId,'user_role'=>'customer'];
    putenv('FIXITPRO_PHASE3B_TEST=1');
    try {
        (new QuotationRequestService($pdo))->create(['services'=>(string)$legacyServiceId]);
    } catch (DomainException $e) {
        $legacyRequestRejected = $e->getMessage() === 'One or more selected services are unavailable.';
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($oldPhase3bFlag === false) {
        putenv('FIXITPRO_PHASE3B_TEST');
    } else {
        putenv('FIXITPRO_PHASE3B_TEST=' . $oldPhase3bFlag);
    }
    if ($oldSession === null) {
        unset($_SESSION);
    } else {
        $_SESSION = $oldSession;
    }
}
phaseACheck($legacyRequestRejected, 'Specific-service request API rejects retired services before creating a booking');
phaseACheck(phaseAUnaffectedTables($pdo) === $beforeUnchangedRows,
    'Rejected booking-request fixture transaction is fully rolled back');
phaseACheck($pdo->query('SELECT * FROM worker_specific_service_eligibility ORDER BY worker_id,service_id')->fetchAll(PDO::FETCH_ASSOC) === $beforeEligibility,
    'Existing worker qualification eligibility and application relationships are unchanged');

$indexes = phaseAIndexDefinitions($pdo);
phaseACheck(isset($indexes['uq_service_category_name_bookable'])
    && $indexes['uq_service_category_name_bookable']['unique']
    && $indexes['uq_service_category_name_bookable']['columns'] === ['category_id','name','available_for_new_bookings']
    && !isset($indexes['uq_service_category_name']),
    'Service name uniqueness permits retained and new catalog versions without altering legacy IDs');

$testAvailabilityId = (int)$pdo->query("SELECT id FROM service_catalog WHERE service_code='catalog_2026_general_cleaning'")->fetchColumn();
$availabilityError = 0;
$pdo->beginTransaction();
try {
    try {
        $pdo->prepare('UPDATE service_catalog SET available_for_new_bookings=2 WHERE id=?')->execute([$testAvailabilityId]);
    } catch (PDOException $e) {
        $availabilityError = (int)($e->errorInfo[1] ?? 0);
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
phaseACheck(in_array($availabilityError, [3819,4025], true), 'Database check constraint rejects invalid booking availability');

$bookableBeforeRerun = $pdo->query('SELECT id,service_code,available_for_new_bookings,updated_at FROM service_catalog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
phaseACheck(applyPhaseAApprovedServiceCatalog($pdo) === 'already_applied', 'Versioned migration rerun is idempotent');
phaseACheck($bookableBeforeRerun === $pdo->query('SELECT id,service_code,available_for_new_bookings,updated_at FROM service_catalog ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    'Idempotent rerun does not alter catalog identifiers, availability or timestamps');
$version = $pdo->prepare("SELECT state,checksum FROM schema_migrations WHERE version='20261204_01_approved_service_catalog'");
$version->execute();
$migrationRecord = $version->fetch(PDO::FETCH_ASSOC);
phaseACheck(($migrationRecord['state'] ?? null) === 'applied'
    && hash_equals((string)($migrationRecord['checksum'] ?? ''), hash_file('sha256', __DIR__ . '/../db/migration_20261204_01_approved_service_catalog.php')),
    'Migration ledger records the applied source checksum');

echo $checks . ' focused Phase A checks passed. No synthetic fixture rows persisted.' . PHP_EOL;
