<?php
declare(strict_types=1);

require_once __DIR__ . '/test_guard.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/service_area.php';
require_once __DIR__ . '/../includes/classes/SpecificServiceDiscovery.php';
require_once __DIR__ . '/../db/migration_20261204_02_general_cleaning_qualification_mapping.php';

$pdo = getDB();
$identity = $pdo->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
if (($identity['db'] ?? null) !== 'skilledworker_backupdb_test' || (int)($identity['port'] ?? 0) !== 3307) {
    throw new RuntimeException('Isolation failure: qualification mapping test requires skilledworker_backupdb_test on port 3307.');
}

function qualificationMappingCheck(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

function qualificationMappingHash(PDO $pdo, string $table, string $where = '', array $params = []): array {
    $rows = $pdo->prepare('SELECT * FROM `' . str_replace('`', '``', $table) . '`' . $where);
    $rows->execute($params);
    $hashes = array_map(static fn(array $row): string => hash('sha256', serialize($row)), $rows->fetchAll(PDO::FETCH_ASSOC));
    sort($hashes);
    return ['count' => count($hashes), 'hash' => hash('sha256', serialize($hashes))];
}

function qualificationMappingProtectedTables(PDO $pdo): array {
    $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    $snapshot = [];
    foreach ($tables as $table) {
        if (in_array($table, [
            'schema_migrations',
            'worker_specific_services',
            'worker_specific_service_credentials',
        ], true)) {
            continue;
        }
        $snapshot[$table] = qualificationMappingHash($pdo, (string)$table);
    }
    return $snapshot;
}

function qualificationMappingTriggers(PDO $pdo): array {
    return $pdo->query("SELECT TRIGGER_NAME,EVENT_MANIPULATION,EVENT_OBJECT_TABLE,ACTION_TIMING,ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME")
        ->fetchAll(PDO::FETCH_ASSOC);
}

$targetId = (int)$pdo->query("SELECT id FROM service_catalog WHERE service_code='catalog_2026_general_cleaning'")->fetchColumn();
if (!$targetId) {
    throw new RuntimeException('Current General Cleaning service is missing.');
}

$sourceCodes = ['general_house_cleaning', 'bathroom_cleaning', 'kitchen_cleaning'];
$marks = implode(',', array_fill(0, count($sourceCodes), '?'));
$sourceAppsQuery = $pdo->prepare("SELECT ws.*,s.service_code FROM worker_specific_services ws
    JOIN service_catalog s ON s.id=ws.service_id WHERE s.service_code IN ($marks) ORDER BY ws.worker_id,s.service_code");
$sourceAppsQuery->execute($sourceCodes);
$sourceAppsBefore = $sourceAppsQuery->fetchAll(PDO::FETCH_ASSOC);
$sourceEvidenceQuery = $pdo->prepare("SELECT e.*,s.service_code FROM worker_specific_service_credentials e
    JOIN service_catalog s ON s.id=e.service_id WHERE s.service_code IN ($marks) ORDER BY e.worker_id,s.service_code,e.certification_id");
$sourceEvidenceQuery->execute($sourceCodes);
$sourceEvidenceBefore = $sourceEvidenceQuery->fetchAll(PDO::FETCH_ASSOC);
$sourceAppsByWorker = [];
foreach ($sourceAppsBefore as $sourceApp) {
    $sourceAppsByWorker[(int)$sourceApp['worker_id']][$sourceApp['service_code']] = $sourceApp;
}
$sourceCredentialsByWorker = [];
foreach ($sourceEvidenceBefore as $sourceEvidence) {
    $sourceCredentialsByWorker[(int)$sourceEvidence['worker_id']][(int)$sourceEvidence['certification_id']] = true;
}
$protectedBefore = qualificationMappingProtectedTables($pdo);
$triggersBefore = qualificationMappingTriggers($pdo);
$otherApplicationsBefore = qualificationMappingHash($pdo, 'worker_specific_services', ' WHERE service_id<>?', [$targetId]);
$otherEvidenceBefore = qualificationMappingHash($pdo, 'worker_specific_service_credentials', ' WHERE service_id<>?', [$targetId]);

$result = applyPhaseAGeneralCleaningQualificationMapping($pdo);
qualificationMappingCheck(in_array($result, ['applied', 'already_applied'], true),
    'Versioned mapping is applied or verified on the authorized isolated database');

$targetAppsQuery = $pdo->prepare('SELECT * FROM worker_specific_services WHERE service_id=? ORDER BY worker_id');
$targetAppsQuery->execute([$targetId]);
$targetApps = $targetAppsQuery->fetchAll(PDO::FETCH_ASSOC);
qualificationMappingCheck(count($targetApps) === 5
    && count(array_filter($targetApps, static fn(array $row): bool => $row['approval_status'] === 'approved'
        && (int)$row['is_active'] === 0
        && $row['starting_price'] === '500.00'
        && $row['starting_price_unit'] === 'Job'
        && $row['reviewed_by'] !== null
        && $row['reviewed_at'] !== null)) === 5,
    'All five complete three-scope approvals are preserved with inactive, unchanged-price proposals');
$targetAppsByWorker = [];
foreach ($targetApps as $targetApp) {
    $targetAppsByWorker[(int)$targetApp['worker_id']] = $targetApp;
}
$approvalHistoryPreserved = count($sourceAppsByWorker) === 5;
foreach ($sourceAppsByWorker as $workerId => $sourceRows) {
    $targetApp = $targetAppsByWorker[$workerId] ?? null;
    $reviewers = [];
    $reviewDates = [];
    $expiryDates = [];
    foreach ($sourceRows as $sourceApp) {
        $reviewers[(int)$sourceApp['reviewed_by']] = true;
        $reviewDates[] = (string)$sourceApp['reviewed_at'];
        if ($sourceApp['approval_valid_until'] !== null) {
            $expiryDates[] = (string)$sourceApp['approval_valid_until'];
        }
    }
    sort($reviewDates);
    sort($expiryDates);
    if (!$targetApp || count($sourceRows) !== 3 || count($reviewers) !== 1
        || (int)$targetApp['reviewed_by'] !== (int)array_key_first($reviewers)
        || $targetApp['reviewed_at'] !== end($reviewDates)
        || $targetApp['approval_valid_until'] !== ($expiryDates ? $expiryDates[0] : null)) {
        $approvalHistoryPreserved = false;
        break;
    }
}
qualificationMappingCheck($approvalHistoryPreserved,
    'Original reviewer attribution and the earliest source approval expiry are preserved without extending validity');

$targetEvidenceQuery = $pdo->prepare("SELECT * FROM worker_specific_service_credentials
    WHERE service_id=? ORDER BY worker_id,certification_id");
$targetEvidenceQuery->execute([$targetId]);
$targetEvidence = $targetEvidenceQuery->fetchAll(PDO::FETCH_ASSOC);
qualificationMappingCheck(count($targetEvidence) === 15
    && count(array_filter($targetEvidence, static fn(array $row): bool => $row['review_status'] === 'verified'
        && $row['evidence_role'] === 'practical_experience'
        && $row['reviewed_by'] !== null
        && $row['reviewed_at'] !== null
        && is_string($row['credential_fingerprint'])
        && strlen($row['credential_fingerprint']) === 64)) === 15,
    'Fifteen valid service-specific relevance approvals are reused without duplicating credential records');
$targetCredentialsByWorker = [];
foreach ($targetEvidence as $targetCredential) {
    $targetCredentialsByWorker[(int)$targetCredential['worker_id']][(int)$targetCredential['certification_id']] = $targetCredential;
}
$credentialHistoryPreserved = count($sourceCredentialsByWorker) === 5;
foreach ($sourceCredentialsByWorker as $workerId => $sourceCredentials) {
    $targetCredentials = $targetCredentialsByWorker[$workerId] ?? [];
    if (array_keys($sourceCredentials) !== array_keys($targetCredentials)) {
        $sourceIds = array_keys($sourceCredentials);
        $targetIds = array_keys($targetCredentials);
        sort($sourceIds);
        sort($targetIds);
        if ($sourceIds !== $targetIds) {
            $credentialHistoryPreserved = false;
            break;
        }
    }
    foreach ($sourceCredentials as $credentialId => $_) {
        $sourceLink = null;
        foreach ($sourceEvidenceBefore as $sourceEvidence) {
            if ((int)$sourceEvidence['worker_id'] === $workerId
                && (int)$sourceEvidence['certification_id'] === $credentialId) {
                $sourceLink = $sourceEvidence;
                break;
            }
        }
        $targetLink = $targetCredentials[$credentialId] ?? null;
        if (!$sourceLink || !$targetLink
            || $targetLink['reviewed_by'] !== $sourceLink['reviewed_by']
            || $targetLink['credential_fingerprint'] !== $sourceLink['credential_fingerprint']) {
            $credentialHistoryPreserved = false;
            break 2;
        }
    }
}
qualificationMappingCheck($credentialHistoryPreserved,
    'Mapped evidence keeps the original credential IDs, relevance reviewer and credential fingerprints');

$eligible = $pdo->prepare('SELECT COUNT(*) FROM worker_specific_service_eligibility WHERE service_id=? AND is_eligible=1');
$eligible->execute([$targetId]);
qualificationMappingCheck((int)$eligible->fetchColumn() === 4,
    'Four active accounts remain qualification-eligible; the inactive account is not broadened into discovery');

$sourceAppsQuery->execute($sourceCodes);
qualificationMappingCheck($sourceAppsQuery->fetchAll(PDO::FETCH_ASSOC) === $sourceAppsBefore,
    'All historical source application rows and approval dates remain unchanged');
$sourceEvidenceQuery->execute($sourceCodes);
qualificationMappingCheck($sourceEvidenceQuery->fetchAll(PDO::FETCH_ASSOC) === $sourceEvidenceBefore,
    'All historical source credential links and review records remain unchanged');
qualificationMappingCheck(qualificationMappingProtectedTables($pdo) === $protectedBefore,
    'Bookings, quotations, notifications, audit history, catalog rows and all unrelated tables remain unchanged');
qualificationMappingCheck(qualificationMappingTriggers($pdo) === $triggersBefore,
    'All database trigger definitions remain unchanged');
qualificationMappingCheck($otherApplicationsBefore === qualificationMappingHash($pdo, 'worker_specific_services', ' WHERE service_id<>?', [$targetId])
    && $otherEvidenceBefore === qualificationMappingHash($pdo, 'worker_specific_service_credentials', ' WHERE service_id<>?', [$targetId]),
    'All non-target worker applications and credential links remain unchanged');

$discovery = SpecificServiceDiscovery::search(
    $pdo,
    ['services' => (string)$targetId],
    10.6765,
    122.9509
);
qualificationMappingCheck($discovery['count'] === 0,
    'No migrated starting-price proposal becomes discoverable before Worker confirmation');

$beforeRerunApps = qualificationMappingHash($pdo, 'worker_specific_services');
$beforeRerunEvidence = qualificationMappingHash($pdo, 'worker_specific_service_credentials');
qualificationMappingCheck(applyPhaseAGeneralCleaningQualificationMapping($pdo) === 'already_applied',
    'Versioned mapping rerun is idempotent');
qualificationMappingCheck($beforeRerunApps === qualificationMappingHash($pdo, 'worker_specific_services')
    && $beforeRerunEvidence === qualificationMappingHash($pdo, 'worker_specific_service_credentials'),
    'Idempotent rerun does not change application or credential rows');

$record = $pdo->query("SELECT state,checksum,completed_steps FROM schema_migrations
    WHERE version='20261204_02_general_cleaning_qualification_mapping'")->fetch(PDO::FETCH_ASSOC);
qualificationMappingCheck(($record['state'] ?? null) === 'applied'
    && hash_equals((string)($record['checksum'] ?? ''), hash_file('sha256', __DIR__ . '/../db/migration_20261204_02_general_cleaning_qualification_mapping.php')),
    'Migration ledger records the applied source checksum');

echo 'Targeted qualification mapping checks passed. No historical or booking fixtures were removed.' . PHP_EOL;
