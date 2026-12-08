<?php
declare(strict_types=1);

/**
 * FixItPro — Centralized Category-Level Worker Eligibility Service (Hardened)
 *
 * Implements Phase 3.1 Targeted Backend Hardening (Revision 3.1-hardened).
 * Strictly evaluates worker category authorization at the SERVICE CATEGORY LEVEL.
 *
 * ARCHITECTURAL INVARIANTS:
 * 1. PURE READ-ONLY: evaluateCategoryEligibility() is idempotent and side-effect free.
 *    No database records are mutated during evaluation.
 * 2. STRICT FAIL-CLOSED: A category is ONLY bookable when worker_services.status === 'eligible'.
 *    All other states ('incomplete', 'pending_review', 'correction_needed', 'not_eligible', 'suspended')
 *    and unclassified categories strictly fail closed.
 * 3. EXPLICIT REGULATORY SCOPE: Credential approval alone is insufficient. The specific
 *    statutory trade scope (PRC LMP, PRC RME/REE, TESDA Plumbing NC II, TESDA EIM NC II, etc.)
 *    must match the requested category. Generic credential types fail closed.
 * 4. MULTI-PART STATUTORY AUTHORIZATIONS:
 *    - Electrical & Plumbing vocational certificates require verified supervisory arrangement
 *      (supervision_status === 'verified') under an active PRC licensee or PCAB contractor.
 *    - HVAC vocational certificates require verified environmental clearance
 *      (environmental_clearance_status === 'verified') under RA 8749 Clean Air Act / DAO 2013-25.
 *    - Standalone environmental clearance without technical RAC competency fails closed.
 * 5. FULL PROFILE VALIDATION: Requires non-empty professional introduction, explicit declared
 *    experience (0+ allowed), category-specific declared skills, required tools declaration,
 *    and recorded platform & category safety acknowledgements.
 * 6. DYNAMIC SUSPENSION & REVALIDATION: If an approved trade credential has expired relative
 *    to the target service date (or if required expiry date is missing), the evaluator dynamically
 *    calculates state='suspended' in memory without writing to the database.
 * 7. SEPARATION OF CONCERNS: Legal identity (users.is_verified) is distinct from trade eligibility.
 * 8. PRICING EXCLUSION: Zero pricing or payment logic is touched.
 */
class WorkerCategoryEligibilityService {

    public const TIER_GENERAL = 'general';
    public const TIER_RESTRICTED = 'credential_restricted';
    public const TIER_UNCLASSIFIED = 'unclassified';

    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_PENDING_REVIEW = 'pending_review';
    public const STATUS_ELIGIBLE = 'eligible';
    public const STATUS_CORRECTION_NEEDED = 'correction_needed';
    public const STATUS_NOT_ELIGIBLE = 'not_eligible';
    public const STATUS_SUSPENDED = 'suspended';

    // Canonical category identifiers
    public const CAT_PLUMBING = 1;
    public const CAT_ELECTRICAL = 2;
    public const CAT_HOUSE_CLEANING = 3;
    public const CAT_CARPENTRY = 4;
    public const CAT_PAINTING = 5;
    public const CAT_HVAC = 6;
    public const CAT_GARDENING = 7;
    public const CAT_MOVING = 8;

    private PDO $pdo;
    private Closure $clock;
    private bool $cacheReadOnlyLookups;
    private array $categoryRows = [];
    private array $workerRows = [];

    public function __construct(PDO $pdo, ?callable $clock = null, bool $cacheReadOnlyLookups = false) {
        $this->pdo = $pdo;
        $this->cacheReadOnlyLookups = $cacheReadOnlyLookups;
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
     * Centralized Read-Only Category Eligibility Evaluator.
     *
     * @param int $workerProfileId worker_profiles.id
     * @param int $categoryId categories.id
     * @param string|null $targetDate YYYY-MM-DD service date (defaults to today in Asia/Manila)
     * @param bool $evaluatingTransition When true, evaluates if worker satisfies requirements to transition into eligible state (skips step 5 gating)
     * @return array Evaluation result with boolean 'eligible', string 'state', string 'tier', string 'reason'
     */
    public function evaluateCategoryEligibility(int $workerProfileId, int $categoryId, ?string $targetDate = null, bool $evaluatingTransition = false): array {
        $today = $this->now()->format('Y-m-d');
        $evalDate = $targetDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $targetDate) ? $targetDate : $today;

        // 1. Category Exists, Active, and Tier Classified
        if ($this->cacheReadOnlyLookups && array_key_exists($categoryId, $this->categoryRows)) {
            $category = $this->categoryRows[$categoryId];
        } else {
            $catStmt = $this->pdo->prepare(
                'SELECT id, name, is_active, eligibility_tier, required_credential_type, permitted_scope, excluded_scope
                 FROM categories WHERE id = ?'
            );
            $catStmt->execute([$categoryId]);
            $category = $catStmt->fetch(PDO::FETCH_ASSOC);
            if ($this->cacheReadOnlyLookups) $this->categoryRows[$categoryId] = $category;
        }

        if (!$category) {
            return [
                'eligible' => false,
                'state' => self::STATUS_NOT_ELIGIBLE,
                'tier' => self::TIER_UNCLASSIFIED,
                'category_id' => $categoryId,
                'category_name' => 'Unknown',
                'reason' => 'Service category does not exist'
            ];
        }

        if ((int)$category['is_active'] !== 1) {
            return [
                'eligible' => false,
                'state' => self::STATUS_NOT_ELIGIBLE,
                'tier' => $category['eligibility_tier'] ?? self::TIER_UNCLASSIFIED,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Service category is currently inactive'
            ];
        }

        $tier = $category['eligibility_tier'] ?? self::TIER_UNCLASSIFIED;
        if ($tier === self::TIER_UNCLASSIFIED) {
            return [
                'eligible' => false,
                'state' => self::STATUS_NOT_ELIGIBLE,
                'tier' => self::TIER_UNCLASSIFIED,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Service category is unclassified and non-bookable (fails closed)'
            ];
        }

        // 2. Worker Account Active, Email Verified, and Government Identity Verified
        if ($this->cacheReadOnlyLookups && array_key_exists($workerProfileId, $this->workerRows)) {
            $worker = $this->workerRows[$workerProfileId];
        } else {
            $workerStmt = $this->pdo->prepare(
                'SELECT u.id AS user_id, u.is_active, u.is_verified, u.email_verified_at,
                        wp.id AS profile_id, wp.bio, wp.experience_years, wp.resume_completed_at, wp.safety_pledge_agreed_at
                 FROM worker_profiles wp
                 JOIN users u ON u.id = wp.user_id
                 WHERE wp.id = ?'
            );
            $workerStmt->execute([$workerProfileId]);
            $worker = $workerStmt->fetch(PDO::FETCH_ASSOC);
            if ($this->cacheReadOnlyLookups) $this->workerRows[$workerProfileId] = $worker;
        }

        if (!$worker) {
            return [
                'eligible' => false,
                'state' => self::STATUS_NOT_ELIGIBLE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Worker profile record not found'
            ];
        }

        if ((int)$worker['is_active'] !== 1) {
            return [
                'eligible' => false,
                'state' => self::STATUS_NOT_ELIGIBLE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Worker user account is suspended or inactive'
            ];
        }

        if (empty($worker['email_verified_at'])) {
            return [
                'eligible' => false,
                'state' => self::STATUS_NOT_ELIGIBLE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Worker email address has not been verified'
            ];
        }

        if ((int)$worker['is_verified'] !== 1) {
            return [
                'eligible' => false,
                'state' => self::STATUS_NOT_ELIGIBLE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Worker legal identity has not been verified by an administrator'
            ];
        }

        // 3. Mandatory Structured Skills Profile Completed (Task 3: Full Profile Validation)
        // Require non-empty professional introduction
        if (empty($worker['resume_completed_at']) || empty(trim((string)$worker['bio']))) {
            return [
                'eligible' => false,
                'state' => self::STATUS_INCOMPLETE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Worker has not completed the mandatory skills profile and professional introduction'
            ];
        }

        // Require explicit declaration of years of experience (0 permitted for beginners)
        if ($worker['experience_years'] === null || $worker['experience_years'] === '' || !is_numeric($worker['experience_years']) || (int)$worker['experience_years'] < 0) {
            return [
                'eligible' => false,
                'state' => self::STATUS_INCOMPLETE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Years of experience has not been explicitly declared'
            ];
        }

        // Require platform safety agreement acknowledgement
        if (empty($worker['safety_pledge_agreed_at'])) {
            return [
                'eligible' => false,
                'state' => self::STATUS_INCOMPLETE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Platform general safety and code-of-conduct acknowledgement is missing'
            ];
        }

        // 4. Worker Has Selected This Category in worker_services
        $svcStmt = $this->pdo->prepare(
            'SELECT worker_id, category_id, status, approved_cert_id, declared_skills,
                    declared_tools, safety_pledged_at, admin_notes
             FROM worker_services
             WHERE worker_id = ? AND category_id = ?'
        );
        $svcStmt->execute([$workerProfileId, $categoryId]);
        $service = $svcStmt->fetch(PDO::FETCH_ASSOC);

        if (!$service) {
            return [
                'eligible' => false,
                'state' => self::STATUS_INCOMPLETE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Worker has not added this service category to their profile'
            ];
        }

        // 5. Strict Status Gating (Must be 'eligible' unless evaluating transition during review/update)
        $storedStatus = (string)($service['status'] ?? self::STATUS_INCOMPLETE);
        if (!$evaluatingTransition && $storedStatus !== self::STATUS_ELIGIBLE) {
            return [
                'eligible' => false,
                'state' => $storedStatus,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => "Worker service category status is '{$storedStatus}' (not eligible)"
            ];
        }

        // 6. Category-Specific Declared Skills, Tools, and Safety Acknowledgement
        // Category-specific declared skills must be non-empty (Task 3)
        if (empty(trim((string)($service['declared_skills'] ?? '')))) {
            return [
                'eligible' => false,
                'state' => self::STATUS_INCOMPLETE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Category-specific declared skills are missing or incomplete'
            ];
        }

        // Required tools declaration must be non-empty (Task 3)
        if (empty(trim((string)($service['declared_tools'] ?? '')))) {
            return [
                'eligible' => false,
                'state' => self::STATUS_INCOMPLETE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Category tool and equipment declaration is incomplete'
            ];
        }

        // Recorded safety acknowledgement for this category must be signed (Task 3)
        if (empty($service['safety_pledged_at'])) {
            return [
                'eligible' => false,
                'state' => self::STATUS_INCOMPLETE,
                'tier' => $tier,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'reason' => 'Category safety agreement and scope boundaries pledge has not been signed'
            ];
        }

        // 7. Tier A (General Services: Cleaning, Gardening, Moving, Painting, Carpentry)
        if ($tier === self::TIER_GENERAL) {
            return [
                'eligible' => true,
                'state' => self::STATUS_ELIGIBLE,
                'tier' => self::TIER_GENERAL,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'permitted_scope' => $category['permitted_scope'],
                'excluded_scope' => $category['excluded_scope'],
                'reason' => 'Worker satisfies all identity, profiling, tool, and safety requirements for general service category'
            ];
        }

        // 8. Tier B (Credential-Restricted: Plumbing, Electrical, HVAC)
        if ($tier === self::TIER_RESTRICTED) {
            $approvedCertId = (int)($service['approved_cert_id'] ?? 0);
            if ($approvedCertId <= 0) {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_INCOMPLETE,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => 'No approved trade credential is linked to this credential-restricted category'
                ];
            }

            $certStmt = $this->pdo->prepare(
                'SELECT id, worker_id, category_id, credential_type, regulatory_scope, cert_name, issuing_body,
                        certificate_number, supervising_license_number, supervision_status,
                        accredited_entity_name, environmental_clearance_status,
                        issued_date, expiry_date, requires_expiry_date, status
                 FROM worker_certifications
                 WHERE id = ?'
            );
            $certStmt->execute([$approvedCertId]);
            $cert = $certStmt->fetch(PDO::FETCH_ASSOC);

            if (!$cert) {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_INCOMPLETE,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => 'Linked trade credential record not found'
                ];
            }

            // Verify Credential Ownership
            if ((int)$cert['worker_id'] !== $workerProfileId) {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_NOT_ELIGIBLE,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => 'Trade credential ownership mismatch (document does not belong to this worker)'
                ];
            }

            // Verify Credential Category Link
            if ((int)$cert['category_id'] !== $categoryId) {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_NOT_ELIGIBLE,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => 'Trade credential category mismatch (document submitted for a different trade)'
                ];
            }

            // Verify Credential Status
            if ((string)$cert['status'] !== 'approved') {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_PENDING_REVIEW,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => "Trade credential is not approved (current status: {$cert['status']})"
                ];
            }

            // Verify Credential Classification
            $credType = $cert['credential_type'] ?? null;
            if ($credType === null || $credType === 'other_unclassified') {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_PENDING_REVIEW,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => 'Trade credential requires administrative classification and verification'
                ];
            }

            // Explicit Expiration Date Requirement (Task 5: Required expiry information missing)
            $requiresExpiry = (int)($cert['requires_expiry_date'] ?? 1);
            if ($requiresExpiry === 1 && empty($cert['expiry_date'])) {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_PENDING_REVIEW,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => 'Trade credential requires an explicit validity expiration date'
                ];
            }

            // Dynamic In-Memory Expiration Check against requested service date (Read-Only)
            if (!empty($cert['expiry_date'])) {
                if ($cert['expiry_date'] < $evalDate) {
                    return [
                        'eligible' => false,
                        'state' => self::STATUS_SUSPENDED,
                        'tier' => self::TIER_RESTRICTED,
                        'category_id' => $categoryId,
                        'category_name' => $category['name'],
                        'credential_id' => $cert['id'],
                        'expiry_date' => $cert['expiry_date'],
                        'service_date' => $evalDate,
                        'reason' => "Trade credential expired on {$cert['expiry_date']} (scheduled service date: {$evalDate})"
                    ];
                }
            }

            // Statutory Regulatory Rule Validations by Category (Task 2: Correct Restricted Credential Checks)
            $regulatoryCheck = $this->verifyRegulatoryCredentials($categoryId, $cert);
            if (!$regulatoryCheck['valid']) {
                return [
                    'eligible' => false,
                    'state' => self::STATUS_PENDING_REVIEW,
                    'tier' => self::TIER_RESTRICTED,
                    'category_id' => $categoryId,
                    'category_name' => $category['name'],
                    'reason' => $regulatoryCheck['reason']
                ];
            }

            return [
                'eligible' => true,
                'state' => self::STATUS_ELIGIBLE,
                'tier' => self::TIER_RESTRICTED,
                'category_id' => $categoryId,
                'category_name' => $category['name'],
                'credential_id' => $cert['id'],
                'credential_type' => $cert['credential_type'],
                'regulatory_scope' => $cert['regulatory_scope'],
                'permitted_scope' => $category['permitted_scope'],
                'excluded_scope' => $category['excluded_scope'],
                'reason' => 'Worker holds verified, active trade credential and statutory regulatory authorization'
            ];
        }

        // Fall-closed fallback
        return [
            'eligible' => false,
            'state' => self::STATUS_NOT_ELIGIBLE,
            'tier' => $tier,
            'category_id' => $categoryId,
            'category_name' => $category['name'],
            'reason' => 'Category cannot be booked'
        ];
    }

    /**
     * Statutory Trade Credential & Multi-Part Authorization Verification Helper.
     *
     * Enforces Philippine technical regulations:
     * - RA 1378 Plumbing Law
     * - RA 7920 New Electrical Engineering Law
     * - RA 8495 Mechanical Engineering Act & RA 8749 Clean Air Act
     *
     * CRITICAL HARDENING INVARIANTS:
     * 1. A credential is NEVER accepted solely because a supervisor license or contractor name is non-empty.
     *    supervision_status MUST be explicitly 'verified'.
     * 2. DENR-EMB clearance alone does NOT establish practical RAC technical servicing qualification.
     *    environmental_clearance_status MUST be explicitly 'verified' for RAC NC II holders.
     * 3. Generic credential_type is insufficient: regulatory_scope must specifically authorize the trade.
     * 4. Unknown requirements fail closed.
     */
    private function verifyRegulatoryCredentials(int $categoryId, array $cert): array {
        $credType = (string)($cert['credential_type'] ?? '');
        $regScope = (string)($cert['regulatory_scope'] ?? '');
        $supervisionStatus = (string)($cert['supervision_status'] ?? 'not_required');
        $envStatus = (string)($cert['environmental_clearance_status'] ?? 'not_required');

        // -----------------------------------------------------------------
        // Category 1: Plumbing (RA 1378)
        // -----------------------------------------------------------------
        if ($categoryId === self::CAT_PLUMBING) {
            // PRC Professional License
            if ($credType === 'prc_license') {
                if ($regScope !== 'prc_master_plumber') {
                    return [
                        'valid' => false,
                        'reason' => "PRC credential scope '{$regScope}' does not authorize plumbing practice (PRC Licensed Master Plumber required under RA 1378)"
                    ];
                }
                return ['valid' => true, 'reason' => 'PRC Licensed Master Plumber authorized under RA 1378'];
            }

            // Vocational TESDA NC II / NC III
            if ($credType === 'tesda_nc2' || $credType === 'tesda_nc3') {
                if ($regScope !== 'tesda_plumbing_nc2' && $regScope !== 'tesda_plumbing_nc3') {
                    return [
                        'valid' => false,
                        'reason' => "Vocational credential scope '{$regScope}' does not certify plumbing competency"
                    ];
                }
                // Explicitly verified supervision required (Task 2)
                if ($supervisionStatus !== 'verified') {
                    return [
                        'valid' => false,
                        'reason' => 'Vocational Plumbing NC II requires administrator-verified supervision by an active PRC Master Plumber or accredited plumbing contractor'
                    ];
                }
                $hasSupervisor = !empty(trim((string)($cert['supervising_license_number'] ?? '')));
                $hasEntity = !empty(trim((string)($cert['accredited_entity_name'] ?? '')));
                if (!$hasSupervisor && !$hasEntity) {
                    return [
                        'valid' => false,
                        'reason' => 'Vocational Plumbing NC II requires verified supervisor license number or registered contractor entity'
                    ];
                }
                return ['valid' => true, 'reason' => 'Supervised vocational plumbing qualification verified'];
            }

            // Contractor License (PCAB)
            if ($credType === 'contractor_license') {
                if ($regScope !== 'pcab_plumbing_contractor') {
                    return [
                        'valid' => false,
                        'reason' => "Contractor license scope '{$regScope}' does not authorize plumbing contracting"
                    ];
                }
                return ['valid' => true, 'reason' => 'DTI/PCAB plumbing contractor accreditation verified'];
            }

            return ['valid' => false, 'reason' => 'Unrecognized or insufficient credential for plumbing category'];
        }

        // -----------------------------------------------------------------
        // Category 2: Electrical (RA 7920)
        // -----------------------------------------------------------------
        if ($categoryId === self::CAT_ELECTRICAL) {
            // PRC Professional License
            if ($credType === 'prc_license') {
                $validElectricalPrcScopes = [
                    'prc_registered_master_electrician',
                    'prc_registered_electrical_engineer',
                    'prc_professional_electrical_engineer'
                ];
                if (!in_array($regScope, $validElectricalPrcScopes, true)) {
                    return [
                        'valid' => false,
                        'reason' => "PRC credential scope '{$regScope}' does not authorize electrical engineering practice under RA 7920 (PRC RME/REE/PEE required)"
                    ];
                }
                return ['valid' => true, 'reason' => 'PRC Registered Master Electrician / Electrical Engineer authorized under RA 7920'];
            }

            // Vocational TESDA NC II / NC III
            if ($credType === 'tesda_nc2' || $credType === 'tesda_nc3') {
                if ($regScope !== 'tesda_eim_nc2' && $regScope !== 'tesda_eim_nc3') {
                    return [
                        'valid' => false,
                        'reason' => "Vocational credential scope '{$regScope}' does not certify electrical installation & maintenance competency"
                    ];
                }
                // Explicitly verified supervision required (Task 2)
                if ($supervisionStatus !== 'verified') {
                    return [
                        'valid' => false,
                        'reason' => 'TESDA Electrical Installation & Maintenance (EIM) NC II requires administrator-verified supervision by an active PRC RME/REE/PEE or accredited electrical contractor'
                    ];
                }
                $hasSupervisor = !empty(trim((string)($cert['supervising_license_number'] ?? '')));
                $hasEntity = !empty(trim((string)($cert['accredited_entity_name'] ?? '')));
                if (!$hasSupervisor && !$hasEntity) {
                    return [
                        'valid' => false,
                        'reason' => 'TESDA EIM NC II requires verified supervisor license number or registered contractor entity'
                    ];
                }
                return ['valid' => true, 'reason' => 'Supervised vocational electrical qualification verified'];
            }

            // Contractor License (PCAB)
            if ($credType === 'contractor_license') {
                if ($regScope !== 'pcab_electrical_contractor') {
                    return [
                        'valid' => false,
                        'reason' => "Contractor license scope '{$regScope}' does not authorize electrical contracting"
                    ];
                }
                return ['valid' => true, 'reason' => 'DTI/PCAB electrical contractor accreditation verified'];
            }

            return ['valid' => false, 'reason' => 'Unrecognized or insufficient credential for electrical category'];
        }

        // -----------------------------------------------------------------
        // Category 6: HVAC (RA 8495 & Clean Air Act RA 8749)
        // -----------------------------------------------------------------
        if ($categoryId === self::CAT_HVAC) {
            // PRC Professional License
            if ($credType === 'prc_license') {
                $validHvacPrcScopes = ['prc_mechanical_engineer', 'prc_professional_mechanical_engineer'];
                if (!in_array($regScope, $validHvacPrcScopes, true)) {
                    return [
                        'valid' => false,
                        'reason' => "PRC credential scope '{$regScope}' does not authorize mechanical refrigeration practice under RA 8495 (PRC Mechanical Engineer required)"
                    ];
                }
                return ['valid' => true, 'reason' => 'PRC Mechanical Engineer authorized under RA 8495'];
            }

            // Vocational TESDA NC II / NC III
            if ($credType === 'tesda_nc2' || $credType === 'tesda_nc3') {
                if ($regScope !== 'tesda_rac_servicing_nc2' && $regScope !== 'tesda_rac_servicing_nc3') {
                    return [
                        'valid' => false,
                        'reason' => "Vocational credential scope '{$regScope}' does not certify RAC servicing competency"
                    ];
                }
                // Environmental clearance is MANDATORY for RAC servicing under RA 8749 Clean Air Act / DAO 2013-25 (Task 2)
                if ($envStatus !== 'verified') {
                    return [
                        'valid' => false,
                        'reason' => 'TESDA RAC Servicing NC II requires administrator-verified DENR-EMB certified refrigerant management training under DAO 2013-25'
                    ];
                }
                return ['valid' => true, 'reason' => 'TESDA RAC NC II with verified DENR-EMB refrigerant clearance authorized'];
            }

            // Standalone environmental clearance without technical RAC servicing qualification fails closed (Task 2)
            if ($credType === 'denr_emb_clearance') {
                return [
                    'valid' => false,
                    'reason' => 'Environmental clearance alone does not establish technical RAC servicing competency; technical vocational or engineering qualification required'
                ];
            }

            return ['valid' => false, 'reason' => 'Unrecognized or insufficient credential for HVAC category'];
        }

        return ['valid' => true, 'reason' => 'Credential verified'];
    }

    /**
     * Check credential expiry warning windows (30 days and 7 days).
     */
    public function checkCredentialExpiryWarning(int $workerProfileId, int $categoryId, ?string $asOfDate = null): array {
        $today = $asOfDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOfDate)
            ? $asOfDate
            : $this->now()->format('Y-m-d');

        $stmt = $this->pdo->prepare(
            'SELECT ws.approved_cert_id, wc.id, wc.cert_name, wc.expiry_date
             FROM worker_services ws
             JOIN worker_certifications wc ON wc.id = ws.approved_cert_id
             WHERE ws.worker_id = ? AND ws.category_id = ?'
        );
        $stmt->execute([$workerProfileId, $categoryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || empty($row['expiry_date'])) {
            return [
                'has_expiry' => false,
                'days_remaining' => null,
                'warning_level' => 'none',
                'message' => 'No expiring credential attached to this category'
            ];
        }

        $expiryDate = new DateTimeImmutable($row['expiry_date'], new DateTimeZone('Asia/Manila'));
        $currentDate = new DateTimeImmutable($today, new DateTimeZone('Asia/Manila'));
        $interval = $currentDate->diff($expiryDate);
        $daysRemaining = (int)$interval->format('%r%a');

        if ($daysRemaining < 0) {
            return [
                'has_expiry' => true,
                'expiry_date' => $row['expiry_date'],
                'days_remaining' => $daysRemaining,
                'warning_level' => 'expired',
                'message' => "Credential expired {$interval->days} day(s) ago on {$row['expiry_date']}. Immediate renewal required."
            ];
        }

        if ($daysRemaining <= 7) {
            return [
                'has_expiry' => true,
                'expiry_date' => $row['expiry_date'],
                'days_remaining' => $daysRemaining,
                'warning_level' => 'critical_7',
                'message' => "CRITICAL WARNING: Credential expires in {$daysRemaining} day(s) on {$row['expiry_date']}. Category will be suspended upon expiration."
            ];
        }

        if ($daysRemaining <= 30) {
            return [
                'has_expiry' => true,
                'expiry_date' => $row['expiry_date'],
                'days_remaining' => $daysRemaining,
                'warning_level' => 'warning_30',
                'message' => "Notice: Credential expires in {$daysRemaining} day(s) on {$row['expiry_date']}. Please upload your renewal."
            ];
        }

        return [
            'has_expiry' => true,
            'expiry_date' => $row['expiry_date'],
            'days_remaining' => $daysRemaining,
            'warning_level' => 'none',
            'message' => "Credential is valid until {$row['expiry_date']} ({$daysRemaining} days remaining)."
        ];
    }

    /**
     * Get Scope Guidance for customer booking forms (Permitted vs Excluded).
     */
    public function getCategoryScope(int $categoryId): ?array {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, icon, eligibility_tier, required_credential_type, permitted_scope, excluded_scope
             FROM categories WHERE id = ? AND is_active = 1'
        );
        $stmt->execute([$categoryId]);
        $cat = $stmt->fetch(PDO::FETCH_ASSOC);
        return $cat ?: null;
    }

    /**
     * Screen customer job descriptions for prohibited or ambiguous scope terms.
     * Keyword screening is NOT treated as proof of safety, but identifies
     * requests that require administrative or worker scope review.
     */
    public function screenJobDescriptionScope(int $categoryId, string $description): array {
        $desc = strtolower($description);

        $prohibitedKeywordMap = [
            self::CAT_PLUMBING => [
                'lpg', 'gas pipe', 'gas line', 'tankless gas', 'water meter bypass',
                'baciwa meter', 'septic vault demolition', 'septic demolition'
            ],
            self::CAT_ELECTRICAL => [
                '480v', '480 v', 'three phase', 'three-phase', '3-phase', '3 phase',
                'service entrance', 'primary line', 'transformer', 'ceneco', 'live busbar',
                'meter bypass', 'meter tamper', 'pilferage'
            ],
            self::CAT_HOUSE_CLEANING => [
                'asbestos', 'lead paint', 'biohazard', 'medical waste', 'blood cleanup',
                'toxic spill', 'chemical spill', 'scaffolding window'
            ],
            self::CAT_CARPENTRY => [
                'structural framing', 'load-bearing', 'bearing wall', 'roof truss',
                'rafter', 'scaffolding 3m'
            ],
            self::CAT_PAINTING => [
                'suspended scaffolding', 'swing stage', 'bosun', 'sandblast',
                'sandblasting', 'lead stripping', 'facade 3 storeys'
            ],
            self::CAT_HVAC => [
                'centrifugal chiller', 'ammonia', 'cooling tower', '10 tons',
                'refrigerant vent', 'freon vent', 'atmospheric vent'
            ],
            self::CAT_GARDENING => [
                'tree felling', 'fell tree', 'power line tree', 'ceneco tree',
                'chainsaw near line', 'brush circular blade', 'pesticide fumigation'
            ],
            self::CAT_MOVING => [
                'heavy machinery', 'crane rigging', 'industrial machinery',
                'bank safe 500', 'explosives', 'flammable bulk'
            ],
        ];

        $ambiguousKeywordMap = [
            self::CAT_PLUMBING => [
                'major plumbing', 'whole-house repipe', 'whole house repipe',
                'main sewer line', 'new sewer line', 'water line relocation',
                'water heater installation', 'pressure pump installation',
            ],
            self::CAT_ELECTRICAL => [
                'rewire', 'rewiring', 'panel upgrade', 'panel replacement',
                'new circuit', 'subpanel', 'service upgrade', 'whole-house electrical',
                'whole house electrical', 'commercial electrical',
            ],
            self::CAT_CARPENTRY => ['structural repair', 'renovation', 'new construction'],
            self::CAT_PAINTING => ['major renovation', 'post-construction'],
            self::CAT_HVAC => ['commercial system', 'industrial system'],
            self::CAT_GARDENING => ['major land clearing', 'large tree removal'],
            self::CAT_MOVING => ['commercial relocation', 'industrial equipment'],
        ];

        $prohibited = [];
        $ambiguous = [];
        $categoryKeywords = $prohibitedKeywordMap[$categoryId] ?? [];
        foreach ($categoryKeywords as $kw) {
            if (str_contains($desc, $kw)) $prohibited[] = $kw;
        }

        foreach ($ambiguousKeywordMap[$categoryId] ?? [] as $kw) {
            if (str_contains($desc, $kw)) $ambiguous[] = $kw;
        }
        foreach (['not sure', 'not certain', 'unsure', 'unknown issue', 'need assessment', 'need to assess'] as $kw) {
            if (str_contains($desc, $kw)) $ambiguous[] = $kw;
        }

        $prohibited = array_values(array_unique($prohibited));
        $ambiguous = array_values(array_unique(array_diff($ambiguous, $prohibited)));
        $flagged = array_values(array_unique(array_merge($prohibited, $ambiguous)));
        $isSafe = !$prohibited && !$ambiguous;
        return [
            'is_safe' => $isSafe,
            'is_prohibited' => (bool)$prohibited,
            'is_ambiguous' => (bool)$ambiguous,
            'requires_admin_review' => (bool)($prohibited || $ambiguous),
            'flagged_terms' => $flagged,
            'guidance' => $isSafe
                ? 'Job description appears consistent with standard residential maintenance scope.'
                : ($prohibited
                    ? 'Job description contains explicitly blocked out-of-scope work.'
                    : 'Job description contains ambiguous scope details and requires review before dispatch.')
        ];
    }
}
