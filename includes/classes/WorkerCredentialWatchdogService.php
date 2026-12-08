<?php
declare(strict_types=1);

/**
 * FixItPro — Worker Credential Expiration Watchdog Service
 *
 * Implements Step 5 of Phase 3 Service-Based Worker Eligibility.
 * Handles audited background status transitions for expired trade credentials.
 *
 * ARCHITECTURAL INVARIANTS:
 * - Separated from read-only evaluation: Status mutations happen ONLY in this audited workflow.
 * - Every status transition logs an immutable entry in admin_audit_log.
 * - Revalidates expiry against requested dates or current system time.
 * - Supports 30-day warning, 7-day warning, and immediate expiration suspension.
 * - NOT scheduled or activated on live database until Phase 5.
 */
class WorkerCredentialWatchdogService {

    private PDO $pdo;
    private Closure $clock;

    public function __construct(PDO $pdo, ?callable $clock = null) {
        $this->pdo = $pdo;
        $this->clock = $clock === null
            ? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'))
            : Closure::fromCallable($clock);
    }

    /**
     * Get current system time as DateTimeImmutable in Asia/Manila.
     */
    public function now(): DateTimeImmutable {
        $now = ($this->clock)();
        if ($now instanceof DateTimeImmutable) {
            return $now;
        }
        if ($now instanceof DateTime) {
            return DateTimeImmutable::createFromMutable($now);
        }
        if (is_int($now)) {
            return (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Manila'));
        }
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    }

    /**
     * Read-only scan of credentials expiring within a given window (e.g. 30 days or 7 days).
     *
     * @param int $withinDays
     * @return array List of affected worker service records
     */
    public function scanExpiringCredentials(int $withinDays = 30): array {
        $today = $this->now()->format('Y-m-d');
        $futureDate = $this->now()->modify("+{$withinDays} days")->format('Y-m-d');

        $stmt = $this->pdo->prepare(
            'SELECT ws.worker_id, ws.category_id, ws.status AS service_status,
                    c.name AS category_name,
                    wc.id AS cert_id, wc.cert_name, wc.expiry_date,
                    u.name AS worker_name, u.email AS worker_email,
                    DATEDIFF(wc.expiry_date, :today) AS days_remaining
             FROM worker_services ws
             JOIN categories c ON c.id = ws.category_id
             JOIN worker_certifications wc ON wc.id = ws.approved_cert_id
             JOIN worker_profiles wp ON wp.id = ws.worker_id
             JOIN users u ON u.id = wp.user_id
             WHERE ws.status = "eligible"
               AND wc.expiry_date IS NOT NULL
               AND wc.expiry_date BETWEEN :today AND :future_date
             ORDER BY wc.expiry_date ASC'
        );
        $stmt->execute([
            ':today' => $today,
            ':future_date' => $futureDate,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Process and suspend expired credentials with full audit trail.
     *
     * @param int $adminUserId The user ID attributing the execution (0 for automated system cron)
     * @return array Summary of processed and suspended records
     */
    public function executeAuditedExpirations(int $adminUserId = 0): array {
        $today = $this->now()->format('Y-m-d');

        // Resolve admin user ID if 0 or invalid
        if ($adminUserId <= 0) {
            $stmtAdmin = $this->pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1 ORDER BY id ASC LIMIT 1");
            $adminUserId = (int)$stmtAdmin->fetchColumn();
            if ($adminUserId <= 0) {
                // Fallback: any active user or first user
                $adminUserId = (int)$this->pdo->query("SELECT id FROM users ORDER BY id ASC LIMIT 1")->fetchColumn();
            }
        }

        // Find all currently 'eligible' worker services whose approved cert has expired
        $stmt = $this->pdo->prepare(
            'SELECT ws.worker_id, ws.category_id, ws.status AS old_status,
                    ws.approved_cert_id, wc.expiry_date, wc.cert_name,
                    c.name AS category_name, u.id AS user_id, u.name AS worker_name
             FROM worker_services ws
             JOIN worker_certifications wc ON wc.id = ws.approved_cert_id
             JOIN categories c ON c.id = ws.category_id
             JOIN worker_profiles wp ON wp.id = ws.worker_id
             JOIN users u ON u.id = wp.user_id
             WHERE ws.status = "eligible"
               AND wc.expiry_date IS NOT NULL
               AND wc.expiry_date < :today'
        );
        $stmt->execute([':today' => $today]);
        $expiredRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $processed = [];
        $updateStmt = $this->pdo->prepare(
            'UPDATE worker_services SET
                status = "suspended",
                admin_notes = CONCAT(COALESCE(admin_notes, ""), "\n[Auto-Suspended on ", :today, ": Approved credential expired on ", :expiry_date, "]"),
                reviewed_at = NOW()
             WHERE worker_id = :worker_id AND category_id = :category_id AND status = "eligible"'
        );

        $auditStmt = $this->pdo->prepare(
            'INSERT INTO admin_audit_log (admin_id, action, target_type, target_id, reason, before_state, after_state)
             VALUES (:admin_id, :action, :target_type, :target_id, :reason, :before_state, :after_state)'
        );

        foreach ($expiredRecords as $rec) {
            $this->pdo->beginTransaction();
            try {
                // Update worker service status to suspended
                $updateStmt->execute([
                    ':today' => $today,
                    ':expiry_date' => $rec['expiry_date'],
                    ':worker_id' => $rec['worker_id'],
                    ':category_id' => $rec['category_id'],
                ]);

                // Create audit entry if valid admin ID is available
                if ($adminUserId > 0) {
                    $auditStmt->execute([
                        ':admin_id' => $adminUserId,
                        ':action' => 'suspend_category_credential_expired',
                        ':target_type' => 'worker_service',
                        ':target_id' => $rec['worker_id'],
                        ':reason' => "Trade credential '{$rec['cert_name']}' for category '{$rec['category_name']}' expired on {$rec['expiry_date']}",
                        ':before_state' => json_encode(['status' => $rec['old_status'], 'cert_id' => $rec['approved_cert_id'], 'expiry' => $rec['expiry_date']]),
                        ':after_state' => json_encode(['status' => 'suspended', 'suspended_at' => $today]),
                    ]);
                }

                $this->pdo->commit();
                $processed[] = [
                    'worker_id' => (int)$rec['worker_id'],
                    'category_id' => (int)$rec['category_id'],
                    'category_name' => $rec['category_name'],
                    'expiry_date' => $rec['expiry_date'],
                    'action' => 'suspended',
                ];
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                error_log("Failed to suspend expired credential for worker {$rec['worker_id']}, category {$rec['category_id']}: " . $e->getMessage());
            }
        }

        return [
            'total_expired_found' => count($expiredRecords),
            'total_suspended' => count($processed),
            'suspended_records' => $processed,
        ];
    }

    /**
     * Audit and notify about expired evidence linked to approved specific services.
     * Runtime eligibility already excludes expired evidence; this stage does not
     * mutate service or booking state.
     */
    public function executeAuditedSpecificServiceExpirations(): array {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('Specific-service credential expiry requires the MySQL maintenance database.');
        }
        if ((int)$this->pdo->query("SELECT GET_LOCK('fixit_specific_service_credential_expiration',0)")->fetchColumn() !== 1) {
            return ['status'=>'overlap','expired_evidence_candidates'=>0,'audited'=>0,'notifications'=>0];
        }

        try {
            $today = $this->now()->format('Y-m-d');
            $adminIds = array_map('intval', $this->pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
            if (!$adminIds) {
                throw new RuntimeException('No active administrator is available to own credential-expiration audit records.');
            }

            $candidateQuery = $this->pdo->prepare(
                "SELECT e.worker_id,e.service_id,e.certification_id,e.evidence_role,
                        wc.cert_name,wc.expiry_date,sc.name AS service_name,wp.user_id
                 FROM worker_specific_service_credentials e
                 JOIN worker_certifications wc ON wc.id=e.certification_id AND wc.worker_id=e.worker_id
                 JOIN worker_specific_services ws ON ws.worker_id=e.worker_id AND ws.service_id=e.service_id
                 JOIN service_catalog sc ON sc.id=e.service_id
                 JOIN worker_profiles wp ON wp.id=e.worker_id
                 WHERE e.review_status='verified' AND wc.status='approved'
                   AND wc.expiry_date IS NOT NULL AND wc.expiry_date<?
                   AND ws.approval_status='approved'
                   AND (e.evidence_role=sc.qualification_class
                     OR (sc.qualification_class='professional_authorization'
                       AND e.evidence_role IN ('technical_competency','professional_authorization')))
                 ORDER BY e.worker_id,e.service_id,e.certification_id,e.evidence_role"
            );
            $candidateQuery->execute([$today]);
            $candidates = $candidateQuery->fetchAll(PDO::FETCH_ASSOC);
            $result = ['status'=>'ok','expired_evidence_candidates'=>count($candidates),'audited'=>0,'notifications'=>0];
            $auditExists = $this->pdo->prepare("SELECT id FROM admin_audit_log
                WHERE action='specific_service.credential_expired'
                  AND target_type='worker_specific_service_credential'
                  AND target_id=? AND reason=? LIMIT 1 FOR UPDATE");
            $auditInsert = $this->pdo->prepare('INSERT INTO admin_audit_log
                (admin_id,action,target_type,target_id,reason,before_state,after_state)
                VALUES (?,"specific_service.credential_expired","worker_specific_service_credential",?,?,?,?)');
            $notificationInsert = $this->pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key)
                VALUES (?,?,?,'verification',?) ON DUPLICATE KEY UPDATE id=id");

            foreach ($candidates as $candidate) {
                $this->pdo->beginTransaction();
                try {
                    $current = $this->pdo->prepare(
                        "SELECT e.review_status,e.evidence_role,wc.status AS credential_status,wc.expiry_date,
                                ws.approval_status
                         FROM worker_specific_service_credentials e
                         JOIN worker_certifications wc ON wc.id=e.certification_id AND wc.worker_id=e.worker_id
                         JOIN worker_specific_services ws ON ws.worker_id=e.worker_id AND ws.service_id=e.service_id
                         WHERE e.worker_id=? AND e.service_id=? AND e.certification_id=? AND e.evidence_role=?
                         FOR UPDATE"
                    );
                    $current->execute([$candidate['worker_id'],$candidate['service_id'],$candidate['certification_id'],$candidate['evidence_role']]);
                    $state = $current->fetch(PDO::FETCH_ASSOC);
                    if (!$state || $state['review_status'] !== 'verified' || $state['credential_status'] !== 'approved'
                        || $state['approval_status'] !== 'approved' || $state['expiry_date'] === null
                        || $state['expiry_date'] >= $today) {
                        $this->pdo->commit();
                        continue;
                    }

                    $reason = sprintf(
                        'Verified evidence expired: worker_profile=%d service_id=%d certification_id=%d role=%s expiry_date=%s',
                        (int)$candidate['worker_id'],
                        (int)$candidate['service_id'],
                        (int)$candidate['certification_id'],
                        (string)$candidate['evidence_role'],
                        (string)$state['expiry_date']
                    );
                    $auditExists->execute([(int)$candidate['certification_id'],$reason]);
                    if ($auditExists->fetchColumn()) {
                        $this->pdo->commit();
                        continue;
                    }

                    $before = [
                        'review_status'=>$state['review_status'],
                        'credential_status'=>$state['credential_status'],
                        'service_approval_status'=>$state['approval_status'],
                        'expiry_date'=>$state['expiry_date'],
                    ];
                    $after = $before + ['eligibility_checked'=>'expired evidence remains excluded by runtime policy'];
                    $auditInsert->execute([
                        $adminIds[0],
                        (int)$candidate['certification_id'],
                        $reason,
                        json_encode($before, JSON_THROW_ON_ERROR),
                        json_encode($after, JSON_THROW_ON_ERROR),
                    ]);
                    ++$result['audited'];

                    $workerUserId = (int)$candidate['user_id'];
                    $message = "Your verified evidence for {$candidate['service_name']} expired on {$state['expiry_date']}. Current evidence is required for new service eligibility; existing bookings are unchanged.";
                    $notificationInsert->execute([
                        $workerUserId,
                        'Specific-service credential expired',
                        $message,
                        "specific-credential-expired:{$candidate['worker_id']}:{$candidate['service_id']}:{$candidate['certification_id']}:worker",
                    ]);
                    $result['notifications'] += $notificationInsert->rowCount() === 1 ? 1 : 0;
                    foreach ($adminIds as $adminId) {
                        $notificationInsert->execute([
                            $adminId,
                            'Specific-service credential expired',
                            "Worker profile #{$candidate['worker_id']} has expired verified evidence for {$candidate['service_name']} (expired {$state['expiry_date']}).",
                            "specific-credential-expired:{$candidate['worker_id']}:{$candidate['service_id']}:{$candidate['certification_id']}:admin:{$adminId}",
                        ]);
                        $result['notifications'] += $notificationInsert->rowCount() === 1 ? 1 : 0;
                    }
                    $this->pdo->commit();
                } catch (Throwable $e) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw $e;
                }
            }
            return $result;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('fixit_specific_service_credential_expiration')")->fetchColumn();
        }
    }
}
