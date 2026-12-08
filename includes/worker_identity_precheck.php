<?php
/** Advisory identity prechecks. Never changes an administrator decision or users.is_verified. */
require_once __DIR__ . '/auth_workflows.php';

function workerIdentityPrecheckTransitionAllowed(string $current, string $next): bool
{
    return ($current === 'pending' && $next === 'processing')
        || ($current === 'processing' && in_array($next, ['ready_for_review', 'needs_resubmission'], true));
}

/** A replacement is optional for uncertain findings and limited to two rounds. */
function workerIdentityCanReplace(array $precheck, int $rounds): bool
{
    if ($rounds >= 2 || !in_array($precheck['status'] ?? '', ['ready_for_review','needs_resubmission'], true)) return false;
    $ocr=json_decode((string)($precheck['ocr_results'] ?? ''),true);
    $checks=is_array($ocr) ? ($ocr['automated_checks'] ?? null) : null;
    return is_array($checks) && ($checks['version'] ?? null)===1
        && in_array($checks['recommendation'] ?? '',
            ['resubmission_recommended','needs_manual_review','processing_failed'],true);
}

function workerIdentityCorrectionRounds(PDO $pdo, int $workerProfileId): int
{
    $query=$pdo->prepare("SELECT COUNT(*) FROM worker_identity_precheck_events e
        JOIN worker_identity_prechecks p ON p.id=e.precheck_id
        JOIN worker_verifications v ON v.worker_id=p.worker_id AND v.submission_group=p.submission_group
          AND v.id=(SELECT MIN(first_row.id) FROM worker_verifications first_row
              WHERE first_row.worker_id=p.worker_id AND first_row.submission_group=p.submission_group)
        WHERE p.worker_id=? AND e.new_status='worker_replaced'
          AND v.id>COALESCE((SELECT MAX(reviewed.id) FROM worker_verifications reviewed
              WHERE reviewed.worker_id=? AND reviewed.reviewed_at IS NOT NULL),0)");
    $query->execute([$workerProfileId,$workerProfileId]);
    return (int)$query->fetchColumn();
}

/** Called only by a trusted server-side checker; no public endpoint accepts these findings. */
function recordWorkerIdentityPrecheck(PDO $pdo, int $workerProfileId, string $group, string $next, array $findings = []): void
{
    if ($workerProfileId < 1 || !preg_match('/^[a-f0-9]{32}$/D', $group)
        || !in_array($next, ['processing', 'ready_for_review', 'needs_resubmission'], true)) {
        throw new InvalidArgumentException('Invalid identity precheck request.');
    }
    $quality = $findings['image_quality_results'] ?? null;
    $ocr = $findings['ocr_results'] ?? null;
    $name = $findings['name_comparison'] ?? 'not_checked';
    $duplicate = $findings['possible_duplicate'] ?? null;
    $authenticity = $findings['authenticity_status'] ?? 'not_checked';
    $recommendation = $findings['recommendation'] ?? 'none';
    if (($quality !== null && !is_array($quality)) || ($ocr !== null && !is_array($ocr))
        || !in_array($name, ['not_checked', 'match', 'mismatch', 'inconclusive'], true)
        || ($duplicate !== null && !is_bool($duplicate))
        || !in_array($authenticity, ['not_checked', 'unverified', 'requires_manual_review'], true)
        || !in_array($recommendation, ['none', 'review', 'resubmit'], true)) {
        throw new InvalidArgumentException('Invalid identity precheck findings.');
    }
    if ($next !== 'processing' && ($quality === null || $ocr === null || $recommendation === 'none')) {
        throw new InvalidArgumentException('Preliminary checks must be recorded before review or resubmission.');
    }
    $qualityJson = $quality === null ? null : json_encode($quality, JSON_THROW_ON_ERROR);
    $ocrJson = $ocr === null ? null : json_encode($ocr, JSON_THROW_ON_ERROR);
    if (strlen($qualityJson ?? '') > 65535 || strlen($ocrJson ?? '') > 65535) {
        throw new InvalidArgumentException('Identity precheck findings are too large.');
    }

    $pdo->beginTransaction();
    try {
        // Match the established user -> worker profile -> evidence lock order.
        $owner = $pdo->prepare('SELECT user_id FROM worker_profiles WHERE id=?');
        $owner->execute([$workerProfileId]);
        $userId = (int)$owner->fetchColumn();
        if (!$userId) throw new DomainException('Identity submission is unavailable.');
        $user = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='worker' FOR UPDATE");
        $user->execute([$userId]);
        if (!$user->fetchColumn()) throw new DomainException('Identity submission is unavailable.');
        $profile = $pdo->prepare('SELECT id FROM worker_profiles WHERE id=? AND user_id=? FOR UPDATE');
        $profile->execute([$workerProfileId, $userId]);
        if (!$profile->fetchColumn()) throw new DomainException('Identity submission is unavailable.');
        $evidence = $pdo->prepare('SELECT document_type,evidence_kind,status FROM worker_verifications WHERE worker_id=? AND submission_group=? ORDER BY id FOR UPDATE');
        $evidence->execute([$workerProfileId, $group]);
        $rows = $evidence->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) throw new DomainException('Identity submission is unavailable.');
        workerIdentityKinds((string)$rows[0]['document_type']);
        $kinds = [];
        foreach ($rows as $row) {
            if ($row['status'] !== 'pending' || $row['document_type'] !== $rows[0]['document_type']
                || !in_array($row['evidence_kind'], ['front', 'back', 'selfie'], true) || isset($kinds[$row['evidence_kind']])) {
                throw new DomainException('Identity submission is incomplete or already reviewed.');
            }
            $kinds[$row['evidence_kind']] = true;
        }
        if (!isset($kinds['front'], $kinds['selfie']) || count($kinds) !== count($rows)) throw new DomainException('Identity submission is incomplete.');
        $entry = $pdo->prepare('SELECT id,status FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=? FOR UPDATE');
        $entry->execute([$workerProfileId, $group]);
        $current = $entry->fetch(PDO::FETCH_ASSOC);
        $old = $current['status'] ?? 'pending';
        if (!workerIdentityPrecheckTransitionAllowed($old, $next)) throw new DomainException('Identity precheck state has changed.');
        if (!$current) {
            $pdo->prepare('INSERT INTO worker_identity_prechecks(worker_id,submission_group) VALUES (?,?)')->execute([$workerProfileId, $group]);
            $precheckId = (int)$pdo->lastInsertId();
        } else $precheckId = (int)$current['id'];
        $update = $pdo->prepare('UPDATE worker_identity_prechecks SET status=?,image_quality_results=COALESCE(?,image_quality_results),ocr_results=COALESCE(?,ocr_results),name_comparison=?,possible_duplicate=?,authenticity_status=?,recommendation=?,updated_at=NOW() WHERE id=?');
        $update->execute([$next,$qualityJson,$ocrJson,$name,$duplicate === null ? null : (int)$duplicate,$authenticity,$recommendation,$precheckId]);
        $pdo->prepare('INSERT INTO worker_identity_precheck_events(precheck_id,old_status,new_status) VALUES (?,?,?)')->execute([$precheckId,$old,$next]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Persist advisory Phase 3 findings on the existing OCR record, exactly once. */
function saveWorkerIdentityAutomatedChecks(PDO $pdo, int $workerProfileId, string $group, array $assessment): bool
{
    if ($workerProfileId < 1 || !preg_match('/^[a-f0-9]{32}$/D',$group)
        || ($assessment['version'] ?? null) !== 1
        || !in_array($assessment['recommendation'] ?? '',
            ['prechecks_passed','needs_manual_review','resubmission_recommended','processing_failed'],true)
        || !in_array($assessment['name']['status'] ?? '',
            ['match','possible_match','mismatch','unable_to_determine'],true)
        || !isset($assessment['image_quality'],$assessment['duplicate'],$assessment['reasons'])
        || !is_array($assessment['image_quality']) || !is_array($assessment['duplicate'])
        || !is_array($assessment['reasons']) || !is_bool($assessment['duplicate']['possible_duplicate'] ?? null)) {
        throw new InvalidArgumentException('Invalid automated identity findings.');
    }
    $pdo->beginTransaction();
    try {
        // Keep the established user -> profile -> evidence -> precheck lock order.
        $owner=$pdo->prepare('SELECT user_id FROM worker_profiles WHERE id=?');
        $owner->execute([$workerProfileId]); $userId=(int)$owner->fetchColumn();
        if (!$userId) throw new DomainException('Identity submission is unavailable.');
        $user=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='worker' FOR UPDATE");
        $user->execute([$userId]);
        if (!$user->fetchColumn()) throw new DomainException('Identity submission is unavailable.');
        $profile=$pdo->prepare('SELECT id FROM worker_profiles WHERE id=? AND user_id=? FOR UPDATE');
        $profile->execute([$workerProfileId,$userId]);
        if (!$profile->fetchColumn()) throw new DomainException('Identity submission is unavailable.');
        $evidence=$pdo->prepare('SELECT document_type,evidence_kind,status FROM worker_verifications WHERE worker_id=? AND submission_group=? ORDER BY id FOR UPDATE');
        $evidence->execute([$workerProfileId,$group]); $rows=$evidence->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) throw new DomainException('Identity submission is unavailable.');
        workerIdentityKinds((string)$rows[0]['document_type']); $kinds=[];
        foreach ($rows as $row) {
            if ($row['status']!=='pending' || $row['document_type']!==$rows[0]['document_type']
                || !in_array($row['evidence_kind'],['front','back','selfie'],true) || isset($kinds[$row['evidence_kind']]))
                throw new DomainException('Identity submission is incomplete or already reviewed.');
            $kinds[$row['evidence_kind']]=true;
        }
        if (!isset($kinds['front'], $kinds['selfie']) || count($kinds)!==count($rows)) throw new DomainException('Identity submission is incomplete.');
        $entry=$pdo->prepare('SELECT id,status,ocr_results FROM worker_identity_prechecks WHERE worker_id=? AND submission_group=? FOR UPDATE');
        $entry->execute([$workerProfileId,$group]); $record=$entry->fetch(PDO::FETCH_ASSOC);
        if (!$record || !in_array($record['status'],['ready_for_review','needs_resubmission'],true))
            throw new DomainException('OCR has not completed for this submission.');
        $ocr=json_decode((string)$record['ocr_results'],true,512,JSON_THROW_ON_ERROR);
        if (!is_array($ocr) || !isset($ocr['images'])) throw new DomainException('OCR results are unavailable.');
        if (isset($ocr['automated_checks'])) { $pdo->commit(); return false; }
        $rounds=workerIdentityCorrectionRounds($pdo,$workerProfileId);
        if ($rounds>=2 && $assessment['recommendation']==='resubmission_recommended') {
            $assessment['recommendation']='needs_manual_review';
            $assessment['reasons'][]='correction_limit_reached';
            $assessment['reasons']=array_values(array_unique($assessment['reasons']));
        }
        $nextStatus=$assessment['recommendation']==='resubmission_recommended'
            ? 'needs_resubmission' : 'ready_for_review';
        $ocr['automated_checks']=$assessment;
        $ocrJson=json_encode($ocr,JSON_THROW_ON_ERROR);
        $qualityJson=json_encode($assessment['image_quality'],JSON_THROW_ON_ERROR);
        if (strlen($ocrJson)>65535 || strlen($qualityJson)>65535)
            throw new InvalidArgumentException('Automated identity findings are too large.');
        $nameStatus=match($assessment['name']['status']) {
            'match'=>'match','mismatch'=>'mismatch',default=>'inconclusive'
        };
        $recommendation=$assessment['recommendation']==='resubmission_recommended'?'resubmit':'review';
        $update=$pdo->prepare('UPDATE worker_identity_prechecks SET status=?,image_quality_results=?,ocr_results=?,name_comparison=?,possible_duplicate=?,recommendation=?,updated_at=NOW() WHERE id=?');
        $update->execute([$nextStatus,$qualityJson,$ocrJson,$nameStatus,(int)$assessment['duplicate']['possible_duplicate'],$recommendation,$record['id']]);
        $pdo->prepare('INSERT INTO worker_identity_precheck_events(precheck_id,old_status,new_status) VALUES (?,?,?)')
            ->execute([$record['id'],$record['status'],$nextStatus]);
        if ($assessment['recommendation']==='resubmission_recommended') {
            $message='Your ID photo could not be read clearly. Please retake it with the entire ID visible, good lighting, and readable text.';
        } elseif ($rounds>=2) {
            $message='Your identity submission needs administrator review after two correction rounds. No further upload is required now.';
        } elseif ($assessment['name']['status']==='mismatch') {
            $message='We could not confirm the name on your ID against your registration details. You may submit a clearer ID photo or await administrator review.';
        } else {
            $message='Your identity screening is ready for administrator review. You may check your verification page for details.';
        }
        $pdo->prepare("INSERT INTO notifications(user_id,title,message,type) VALUES (?,'Identity Screening Update',?,'info')")
            ->execute([$userId,$message]);
        $pdo->commit();
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** One count per pending identity application, not per front/back/selfie row. */
function workerIdentityPendingReviewCounts(PDO $pdo): array
{
    $row=$pdo->query("SELECT
        COUNT(*) AS pending,
        COALESCE(SUM(outcome='prechecks_passed'),0) AS prechecks_passed,
        COALESCE(SUM(outcome='needs_manual_review'),0) AS needs_manual_review,
        COALESCE(SUM(outcome='resubmission_recommended'),0) AS resubmission_recommended,
        COALESCE(SUM(outcome='processing_failed'),0) AS processing_failed,
        COALESCE(SUM(outcome IS NULL OR outcome NOT IN
          ('prechecks_passed','needs_manual_review','resubmission_recommended','processing_failed')),0) AS not_checked
      FROM (SELECT JSON_UNQUOTE(JSON_EXTRACT(p.ocr_results,'$.automated_checks.recommendation')) AS outcome
        FROM worker_verifications x LEFT JOIN worker_identity_prechecks p
          ON p.worker_id=x.worker_id AND p.submission_group=x.submission_group
        WHERE x.status='pending' AND (x.submission_group IS NULL OR x.id=(SELECT MIN(y.id)
          FROM worker_verifications y WHERE y.worker_id=x.worker_id AND y.submission_group=x.submission_group))) summary_rows")
        ->fetch(PDO::FETCH_ASSOC);
    return array_map('intval',$row ?: []);
}
