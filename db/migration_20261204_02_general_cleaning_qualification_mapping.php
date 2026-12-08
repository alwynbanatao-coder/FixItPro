<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/classes/WorkerSpecificServiceManagement.php';
require_once __DIR__ . '/phasec_migration_authorization.php';

function phaseAGeneralCleaningPriceUnitsCompatible(string $workerUnit, string $serviceUnit): bool {
    $workerUnit = mb_strtolower(trim($workerUnit));
    $serviceUnit = mb_strtolower(trim($serviceUnit));

    return $workerUnit === $serviceUnit
        || ($workerUnit === 'job' && $serviceUnit === 'visit')
        || ($workerUnit === 'visit' && $serviceUnit === 'job');
}

function phaseAGeneralCleaningMappingPostconditions(PDO $pdo, bool $allowFreshInstall = false): void {
    $target = $pdo->query("SELECT category_id,is_active,available_for_new_bookings,qualification_class,reference_price_unit
        FROM service_catalog WHERE service_code='catalog_2026_general_cleaning'")->fetch(PDO::FETCH_ASSOC);
    if (!$target || (int)$target['category_id'] !== 3 || (int)$target['is_active'] !== 1
        || (int)$target['available_for_new_bookings'] !== 1
        || $target['qualification_class'] !== 'practical_experience'
        || $target['reference_price_unit'] !== 'Visit') {
        throw new RuntimeException('General Cleaning qualification-mapping target no longer matches its approved catalog postconditions.');
    }

    $sources = $pdo->query("SELECT service_code,category_id,is_active,available_for_new_bookings,qualification_class
        FROM service_catalog WHERE service_code IN ('general_house_cleaning','bathroom_cleaning','kitchen_cleaning')")
        ->fetchAll(PDO::FETCH_ASSOC);
    if (!$sources && $allowFreshInstall) {
        $legacyCodes = array_keys(phaseAOldCatalogCategories());
        $marks = implode(',', array_fill(0, count($legacyCodes), '?'));
        $q = $pdo->prepare("SELECT COUNT(*) FROM service_catalog WHERE service_code IN ($marks)");
        $q->execute($legacyCodes);
        if ((int)$q->fetchColumn() === 0) {
            return;
        }
    }
    $byCode = [];
    foreach ($sources as $source) {
        $byCode[(string)$source['service_code']] = $source;
    }
    foreach (['general_house_cleaning', 'bathroom_cleaning', 'kitchen_cleaning'] as $code) {
        $source = $byCode[$code] ?? null;
        if (!$source || (int)$source['category_id'] !== 3 || (int)$source['is_active'] !== 1
            || (int)$source['available_for_new_bookings'] !== 0
            || $source['qualification_class'] !== 'practical_experience') {
            throw new RuntimeException('A historical cleaning source no longer matches its migration postconditions: ' . $code);
        }
    }
}

function applyPhaseAGeneralCleaningQualificationMapping(PDO $pdo): string {
    if ($pdo->inTransaction()) {
        throw new RuntimeException('Run the qualification mapping outside an existing transaction.');
    }

    $identity = $pdo->query('SELECT DATABASE() db,@@port port')->fetch(PDO::FETCH_ASSOC);
    $target = getenv('DB_NAME');
    $isolatedTargets = ['skilledworker_backupdb_test', 'fixitpro_phasec_migration_rehearsal_test', 'fixitpro_phasec_legacy_rehearsal_test', 'fixitpro_phasec_legacy_final_test'];
    if (!is_string($target) || !phaseCMigrationTargetAuthorized($pdo, $target, $isolatedTargets)) {
        throw new RuntimeException('Qualification mapping requires an isolated test target or the explicit CLI deployment approval for skilledworker_backupdb:3307.');
    }

    $baseVersion = '20261204_01_approved_service_catalog';
    $base = $pdo->prepare('SELECT checksum,state FROM schema_migrations WHERE version=?');
    $base->execute([$baseVersion]);
    $baseRecord = $base->fetch(PDO::FETCH_ASSOC);
    $baseFile = __DIR__ . '/migration_20261204_01_approved_service_catalog.php';
    if (!$baseRecord || $baseRecord['state'] !== 'applied'
        || (!hash_equals((string)$baseRecord['checksum'], hash_file('sha256', $baseFile))
            && !hash_equals((string)$baseRecord['checksum'], '0ae4e65385769a3ac83683084dae75ceef039b9966575d0197f74020b272aa4d'))) {
        throw new RuntimeException('The verified Phase A catalog migration and checksum are required.');
    }

    $version = '20261204_02_general_cleaning_qualification_mapping';
    $checksum = hash_file('sha256', __FILE__);
    $previousChecksum = 'f4f6c3e2180742028eeba9aee588c5ff653dc3c5cda186288ce98f1aaa5c952e';
    $lockName = 'phase_a_qualification_mapping:' . (string)$identity['db'];
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new RuntimeException('Another qualification mapping is running.');
    }

    $recorded = false;
    try {
        $find = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $find->execute([$version]);
        $record = $find->fetch(PDO::FETCH_ASSOC);
        if ($record) {
            if (!hash_equals((string)$record['checksum'], $checksum)
                && !hash_equals((string)$record['checksum'], $previousChecksum)) {
                throw new RuntimeException('Qualification mapping checksum changed; refusing a silent revision.');
            }
            if ($record['state'] === 'applied') {
                $completed = json_decode((string)$record['completed_steps'], true, 512, JSON_THROW_ON_ERROR);
                phaseAGeneralCleaningMappingPostconditions($pdo, !empty($completed['fresh_install_no_legacy_sources']));
                return 'already_applied';
            }
            $pdo->prepare("UPDATE schema_migrations SET state='running',completed_steps='{}',last_error=NULL WHERE version=?")
                ->execute([$version]);
        } else {
            $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at)
                VALUES (?,?,'running','{}',NOW())")->execute([$version, $checksum]);
        }
        $recorded = true;

        phaseAGeneralCleaningMappingPostconditions($pdo, true);
        $sourceCodes = ['general_house_cleaning', 'bathroom_cleaning', 'kitchen_cleaning'];
        $marks = implode(',', array_fill(0, count($sourceCodes), '?'));
        $sourceCount = $pdo->prepare("SELECT COUNT(*) FROM service_catalog WHERE service_code IN ($marks)");
        $sourceCount->execute($sourceCodes);
        if ((int)$sourceCount->fetchColumn() === 0) {
            $legacyCodes = array_keys(phaseAOldCatalogCategories());
            $legacyMarks = implode(',', array_fill(0, count($legacyCodes), '?'));
            $legacyCount = $pdo->prepare("SELECT COUNT(*) FROM service_catalog WHERE service_code IN ($legacyMarks)");
            $legacyCount->execute($legacyCodes);
            if ((int)$legacyCount->fetchColumn() !== 0) {
                throw new RuntimeException('Historical cleaning source services are missing from a non-fresh catalog.');
            }
            $steps = [
                'mapping' => 'Fresh canonical installation has no legacy service applications to map',
                'applications_created' => 0,
                'verified_credentials_reused' => 0,
                'inactive_starting_price_proposals' => 0,
                'worker_confirmation_required_before_activation' => true,
                'skipped_existing_target_applications' => 0,
                'skipped_incomplete_or_unverified_scope' => 0,
                'historical_source_rows_modified' => 0,
                'fresh_install_no_legacy_sources' => true,
            ];
            $pdo->prepare("UPDATE schema_migrations
                SET state='applied',completed_steps=?,last_error=NULL,applied_at=COALESCE(applied_at,NOW())
                WHERE version=?")->execute([json_encode($steps, JSON_THROW_ON_ERROR), $version]);
            return 'fresh_install_no_legacy_sources';
        }
        $pdo->beginTransaction();

        $targetQuery = $pdo->prepare("SELECT * FROM service_catalog
            WHERE service_code='catalog_2026_general_cleaning' FOR UPDATE");
        $targetQuery->execute();
        $target = $targetQuery->fetch(PDO::FETCH_ASSOC);
        if (!$target || (int)$target['category_id'] !== 3 || (int)$target['is_active'] !== 1
            || (int)$target['available_for_new_bookings'] !== 1
            || $target['qualification_class'] !== 'practical_experience'
            || $target['reference_price_unit'] !== 'Visit') {
            throw new RuntimeException('The current General Cleaning target does not match the approved catalog.');
        }

        $sourceQuery = $pdo->prepare("SELECT service_code,category_id,is_active,available_for_new_bookings,qualification_class
            FROM service_catalog WHERE service_code IN ($marks) FOR UPDATE");
        $sourceQuery->execute($sourceCodes);
        $sources = [];
        foreach ($sourceQuery->fetchAll(PDO::FETCH_ASSOC) as $source) {
            $sources[$source['service_code']] = $source;
        }
        foreach ($sourceCodes as $code) {
            $source = $sources[$code] ?? null;
            if (!$source || (int)$source['category_id'] !== 3 || (int)$source['is_active'] !== 1
                || (int)$source['available_for_new_bookings'] !== 0
                || $source['qualification_class'] !== 'practical_experience') {
                throw new RuntimeException('A historical cleaning source is missing or has changed: ' . $code);
            }
        }

        $workerQuery = $pdo->query("SELECT DISTINCT ws.worker_id FROM worker_specific_services ws
            JOIN service_catalog s ON s.id=ws.service_id
            WHERE s.service_code IN ('general_house_cleaning','bathroom_cleaning','kitchen_cleaning')
            ORDER BY ws.worker_id");
        $workerIds = array_map('intval', $workerQuery->fetchAll(PDO::FETCH_COLUMN));
        $applicationQuery = $pdo->prepare("SELECT ws.*,s.service_code FROM worker_specific_services ws
            JOIN service_catalog s ON s.id=ws.service_id
            WHERE ws.worker_id=? AND s.service_code IN ($marks)
            ORDER BY s.service_code FOR UPDATE");
        $existingTarget = $pdo->prepare('SELECT worker_id FROM worker_specific_services WHERE worker_id=? AND service_id=? FOR UPDATE');
        $evidenceQuery = $pdo->prepare("SELECT e.certification_id,e.evidence_role,e.review_status,
                e.reviewed_by AS relevance_reviewed_by,e.reviewed_at AS relevance_reviewed_at,
                e.review_notes AS relevance_review_notes,e.credential_fingerprint,wc.*
            FROM worker_specific_service_credentials e
            JOIN worker_certifications wc ON wc.id=e.certification_id AND wc.worker_id=e.worker_id
            WHERE e.worker_id=? AND e.service_id=? FOR UPDATE");
        $insertApplication = $pdo->prepare("INSERT INTO worker_specific_services
            (worker_id,service_id,starting_price,starting_price_unit,approval_status,evidence_summary,review_notes,
             reviewed_by,reviewed_at,approval_valid_until,is_active)
            VALUES (?,?,?,?,'approved',?,?,?,?,?,0)");
        $insertEvidence = $pdo->prepare("INSERT INTO worker_specific_service_credentials
            (worker_id,service_id,certification_id,evidence_role,review_status,reviewed_by,reviewed_at,review_notes,credential_fingerprint)
            VALUES (?,?,?,'practical_experience','verified',?,?,?,?)");

        $now = (string)$pdo->query('SELECT NOW()')->fetchColumn();
        $today = (string)$pdo->query('SELECT CURRENT_DATE')->fetchColumn();
        $created = 0;
        $reusedCredentials = 0;
        $priceProposals = 0;
        $skippedExisting = 0;
        $skippedIncomplete = 0;

        foreach ($workerIds as $workerId) {
            $existingTarget->execute([$workerId, (int)$target['id']]);
            if ($existingTarget->fetchColumn()) {
                ++$skippedExisting;
                continue;
            }

            $applicationQuery->execute(array_merge([$workerId], $sourceCodes));
            $applications = [];
            foreach ($applicationQuery->fetchAll(PDO::FETCH_ASSOC) as $application) {
                $applications[$application['service_code']] = $application;
            }
            if (count($applications) !== count($sourceCodes)) {
                ++$skippedIncomplete;
                continue;
            }

            $reviewerId = null;
            $latestReviewedAt = null;
            $approvalValidUntil = null;
            $sourceTrail = [];
            $completeApproval = true;
            foreach ($sourceCodes as $code) {
                $application = $applications[$code];
                if ($application['approval_status'] !== 'approved'
                    || empty($application['reviewed_by'])
                    || empty($application['reviewed_at'])
                    || $application['reviewed_at'] > $now) {
                    $completeApproval = false;
                    break;
                }
                if ($reviewerId !== null && (int)$application['reviewed_by'] !== $reviewerId) {
                    $completeApproval = false;
                    break;
                }
                $reviewerId = (int)$application['reviewed_by'];
                if ($latestReviewedAt === null || $application['reviewed_at'] > $latestReviewedAt) {
                    $latestReviewedAt = (string)$application['reviewed_at'];
                }
                if ($application['approval_valid_until'] !== null
                    && ($approvalValidUntil === null || $application['approval_valid_until'] < $approvalValidUntil)) {
                    $approvalValidUntil = (string)$application['approval_valid_until'];
                }
                $sourceTrail[] = $code . ' approved at ' . $application['reviewed_at'];
            }
            if (!$completeApproval) {
                ++$skippedIncomplete;
                continue;
            }

            $evidenceByCredential = [];
            $hasEvidenceForEverySource = true;
            foreach ($sourceCodes as $code) {
                $application = $applications[$code];
                $evidenceQuery->execute([$workerId, (int)$application['service_id']]);
                $validForSource = 0;
                foreach ($evidenceQuery->fetchAll(PDO::FETCH_ASSOC) as $evidence) {
                    $issuedDate = $evidence['issued_date'];
                    $expiryDate = $evidence['expiry_date'];
                    $validCredential = $evidence['status'] === 'approved'
                        && !empty($evidence['reviewed_by'])
                        && !empty($evidence['reviewed_at'])
                        && $evidence['reviewed_at'] <= $now
                        && ($issuedDate === null || $issuedDate <= $today)
                        && ($expiryDate !== null
                            ? $expiryDate >= $today
                            : (int)$evidence['requires_expiry_date'] === 0);
                    $validRelevance = $evidence['evidence_role'] === 'practical_experience'
                        && $evidence['review_status'] === 'verified'
                        && !empty($evidence['relevance_reviewed_by'])
                        && !empty($evidence['relevance_reviewed_at'])
                        && $evidence['relevance_reviewed_at'] <= $now;
                    $categoryMatches = $evidence['category_id'] === null
                        || (int)$evidence['category_id'] === (int)$target['category_id'];
                    $fingerprint = (string)($evidence['credential_fingerprint'] ?? '');
                    if (!$validCredential || !$validRelevance || !$categoryMatches
                        || $fingerprint === ''
                        || !hash_equals($fingerprint, WorkerSpecificServiceManagement::fingerprint($evidence))
                        || !WorkerSpecificServiceManagement::credentialMatchesServiceCompetency(
                            $target,
                            $evidence,
                            'practical_experience'
                        )) {
                        continue;
                    }

                    ++$validForSource;
                    $credentialId = (int)$evidence['certification_id'];
                    if (!isset($evidenceByCredential[$credentialId])) {
                        $evidenceByCredential[$credentialId] = [
                            'reviewed_by' => (int)$evidence['relevance_reviewed_by'],
                            'reviewed_at' => (string)$evidence['relevance_reviewed_at'],
                            'fingerprint' => $fingerprint,
                            'source_codes' => [$code],
                        ];
                        continue;
                    }

                    $existing = $evidenceByCredential[$credentialId];
                    if ($existing['reviewed_by'] !== (int)$evidence['relevance_reviewed_by']
                        || !hash_equals($existing['fingerprint'], $fingerprint)) {
                        $hasEvidenceForEverySource = false;
                        break 2;
                    }
                    $evidenceByCredential[$credentialId]['source_codes'][] = $code;
                    if ($evidence['relevance_reviewed_at'] > $evidenceByCredential[$credentialId]['reviewed_at']) {
                        $evidenceByCredential[$credentialId]['reviewed_at'] = (string)$evidence['relevance_reviewed_at'];
                    }
                }
                if ($validForSource === 0) {
                    $hasEvidenceForEverySource = false;
                    break;
                }
            }
            if (!$hasEvidenceForEverySource || !$evidenceByCredential) {
                ++$skippedIncomplete;
                continue;
            }

            $prices = [];
            $units = [];
            foreach ($sourceCodes as $code) {
                $application = $applications[$code];
                if ($application['starting_price'] === null || $application['starting_price_unit'] === null
                    || (float)$application['starting_price'] <= 0) {
                    $prices = [];
                    $units = [];
                    break;
                }
                $prices[number_format((float)$application['starting_price'], 2, '.', '')] = true;
                $units[mb_strtolower(trim((string)$application['starting_price_unit']))] = (string)$application['starting_price_unit'];
            }

            $startingPrice = null;
            $startingPriceUnit = null;
            if (count($prices) === 1 && count($units) === 1) {
                $sourceUnit = reset($units);
                if (phaseAGeneralCleaningPriceUnitsCompatible($sourceUnit, (string)$target['reference_price_unit'])) {
                    $startingPrice = (string)array_key_first($prices);
                    $startingPriceUnit = $sourceUnit;
                    ++$priceProposals;
                }
            }

            $sourceDescription = 'General house cleaning, bathroom cleaning, and kitchen cleaning';
            $evidenceSummary = 'Existing verified practical-experience evidence covers each mapped source scope for General Cleaning. Source applications: '
                . implode(', ', $sourceCodes) . '.';
            $history = 'Phase A equivalent-scope mapping; no new Administrator decision or broader competency is recorded. '
                . 'Source review history: ' . implode('; ', $sourceTrail) . '. ';
            if ($startingPrice !== null) {
                $history .= 'Retained PHP ' . $startingPrice . ' / ' . $startingPriceUnit
                    . ' once as an inactive proposal because all three source rates agree. The original unit is unchanged; Worker confirmation is required before activation.';
            } else {
                $history .= 'No Starting Price was carried because mapped rates or units did not agree; Worker confirmation is required before activation.';
            }

            $insertApplication->execute([
                $workerId,
                (int)$target['id'],
                $startingPrice,
                $startingPriceUnit,
                $evidenceSummary,
                $history,
                $reviewerId,
                $latestReviewedAt,
                $approvalValidUntil,
            ]);

            foreach ($evidenceByCredential as $credentialId => $evidence) {
                $linkNote = 'Existing relevance approval mapped from '
                    . implode(', ', array_values(array_unique($evidence['source_codes'])))
                    . '; original service review retained for this sub-scope only.';
                $insertEvidence->execute([
                    $workerId,
                    (int)$target['id'],
                    $credentialId,
                    $evidence['reviewed_by'],
                    $evidence['reviewed_at'],
                    $linkNote,
                    $evidence['fingerprint'],
                ]);
                ++$reusedCredentials;
            }
            ++$created;
        }

        $steps = [
            'mapping' => $sourceDescription . ' -> General Cleaning; complete evidence union required',
            'applications_created' => $created,
            'verified_credentials_reused' => $reusedCredentials,
            'inactive_starting_price_proposals' => $priceProposals,
            'worker_confirmation_required_before_activation' => true,
            'skipped_existing_target_applications' => $skippedExisting,
            'skipped_incomplete_or_unverified_scope' => $skippedIncomplete,
            'historical_source_rows_modified' => 0,
        ];
        $pdo->prepare("UPDATE schema_migrations
            SET state='applied',completed_steps=?,last_error=NULL,applied_at=COALESCE(applied_at,NOW())
            WHERE version=?")->execute([json_encode($steps, JSON_THROW_ON_ERROR), $version]);
        $pdo->commit();
        return 'applied';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($recorded) {
            $pdo->prepare("UPDATE schema_migrations SET state='failed',last_error=? WHERE version=?")
                ->execute([substr($e->getMessage(), 0, 2000), $version]);
        }
        throw $e;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}
