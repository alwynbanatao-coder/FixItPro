<?php
/**
 * FixItPro — Demo Worker Accounts Eligibility Activation Script
 *
 * Configures the 5 demo worker accounts for defense/presentation:
 * - Carlos: Plumbing, Electrical, Moving, HVAC
 * - Ana: House Cleaning, Painting, Gardening
 * - Miguel: Plumbing, Electrical, HVAC, Moving
 * - Sofia: House Cleaning, Painting, Carpentry
 * - Elena: Gardening, House Cleaning, Painting
 *
 * Implements strict Philippine statutory rules enforced by WorkerCategoryEligibilityService:
 * - PRC / TESDA NC II credentials with verified supervision for Plumbing & Electrical
 * - TESDA RAC Servicing NC II with verified environmental clearance for HVAC
 * - Completed skills profile, tool declaration, and safety pledges for General Services
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/classes/WorkerCategoryEligibilityService.php';

$pdo = getDB();
$svc = new WorkerCategoryEligibilityService($pdo);

echo "========================================================\n";
echo " FixItPro: Demo Worker Accounts Eligibility Activation\n";
echo "========================================================\n\n";

$pdo->beginTransaction();

try {
    // 1. Update worker_profiles for Miguel (4), Sofia (3), Elena (5)
    $stmt = $pdo->prepare("
        UPDATE worker_profiles 
        SET safety_pledge_agreed_at = COALESCE(safety_pledge_agreed_at, NOW()),
            resume_completed_at = COALESCE(resume_completed_at, NOW()),
            is_available = 1
        WHERE id IN (1, 2, 3, 4, 5)
    ");
    $stmt->execute();
    echo "✓ Worker profiles (1-5) updated with active availability, safety pledge, and completed resume.\n";

    // 2. Configure Carlos (worker_id 1) existing certs for Plumbing (1) and Electrical (2)
    $pdo->exec("
        UPDATE worker_certifications 
        SET regulatory_scope = 'tesda_plumbing_nc2',
            supervision_status = 'verified',
            supervising_license_number = 'PRC-MP-0012345',
            status = 'approved',
            expiry_date = '2029-12-31',
            requires_expiry_date = 1,
            reviewed_by = 1,
            reviewed_at = NOW()
        WHERE id = 1 AND worker_id = 1
    ");

    $pdo->exec("
        UPDATE worker_certifications 
        SET regulatory_scope = 'tesda_eim_nc2',
            supervision_status = 'verified',
            supervising_license_number = 'PRC-RME-0023456',
            status = 'approved',
            expiry_date = '2028-11-15',
            requires_expiry_date = 1,
            reviewed_by = 1,
            reviewed_at = NOW()
        WHERE id = 2 AND worker_id = 1
    ");
    echo "✓ Carlos Plumbing & Electrical trade credentials aligned with statutory scope codes & verified supervision.\n";

    // 3. Ensure Carlos HVAC cert
    $stmt = $pdo->prepare("SELECT id FROM worker_certifications WHERE worker_id = 1 AND category_id = 6 LIMIT 1");
    $stmt->execute();
    $carlosHvacCertId = (int)$stmt->fetchColumn();

    if ($carlosHvacCertId <= 0) {
        $stmt = $pdo->prepare("
            INSERT INTO worker_certifications (
                worker_id, category_id, credential_type, regulatory_scope, cert_name, issuing_body,
                certificate_number, environmental_clearance_status, supervision_status, requires_expiry_date,
                expiry_date, status, reviewed_by, reviewed_at, created_at
            ) VALUES (
                1, 6, 'tesda_nc2', 'tesda_rac_servicing_nc2', 'TESDA RAC Servicing (DOMRAC) NC II', 'TESDA',
                'TESDA-RAC-2026-015', 'verified', 'not_required', 1,
                '2029-12-31', 'approved', 1, NOW(), NOW()
            )
        ");
        $stmt->execute();
        $carlosHvacCertId = (int)$pdo->lastInsertId();
    } else {
        $pdo->prepare("
            UPDATE worker_certifications
            SET credential_type = 'tesda_nc2',
                regulatory_scope = 'tesda_rac_servicing_nc2',
                environmental_clearance_status = 'verified',
                status = 'approved',
                expiry_date = '2029-12-31',
                requires_expiry_date = 1,
                reviewed_by = 1,
                reviewed_at = NOW()
            WHERE id = ?
        ")->execute([$carlosHvacCertId]);
    }
    echo "✓ Carlos HVAC credential verified with statutory environmental clearance.\n";

    // 4. Ensure Miguel (worker_id 4) certs: Plumbing (1), Electrical (2), HVAC (6)
    // 4a. Plumbing
    $stmt = $pdo->prepare("SELECT id FROM worker_certifications WHERE worker_id = 4 AND category_id = 1 LIMIT 1");
    $stmt->execute();
    $miguelPlumbCertId = (int)$stmt->fetchColumn();
    if ($miguelPlumbCertId <= 0) {
        $stmt = $pdo->prepare("
            INSERT INTO worker_certifications (
                worker_id, category_id, credential_type, regulatory_scope, cert_name, issuing_body,
                certificate_number, supervising_license_number, supervision_status, environmental_clearance_status,
                requires_expiry_date, expiry_date, status, reviewed_by, reviewed_at, created_at
            ) VALUES (
                4, 1, 'tesda_nc2', 'tesda_plumbing_nc2', 'TESDA Plumbing NC II', 'TESDA',
                'TESDA-PLM-2026-042', 'PRC-MP-0056789', 'verified', 'not_required',
                1, '2029-12-31', 'approved', 1, NOW(), NOW()
            )
        ");
        $stmt->execute();
        $miguelPlumbCertId = (int)$pdo->lastInsertId();
    } else {
        $pdo->prepare("
            UPDATE worker_certifications
            SET credential_type = 'tesda_nc2',
                regulatory_scope = 'tesda_plumbing_nc2',
                supervising_license_number = 'PRC-MP-0056789',
                supervision_status = 'verified',
                status = 'approved',
                expiry_date = '2029-12-31',
                requires_expiry_date = 1,
                reviewed_by = 1,
                reviewed_at = NOW()
            WHERE id = ?
        ")->execute([$miguelPlumbCertId]);
    }

    // 4b. Electrical
    $stmt = $pdo->prepare("SELECT id FROM worker_certifications WHERE worker_id = 4 AND category_id = 2 LIMIT 1");
    $stmt->execute();
    $miguelElecCertId = (int)$stmt->fetchColumn();
    if ($miguelElecCertId <= 0) {
        $stmt = $pdo->prepare("
            INSERT INTO worker_certifications (
                worker_id, category_id, credential_type, regulatory_scope, cert_name, issuing_body,
                certificate_number, supervising_license_number, supervision_status, environmental_clearance_status,
                requires_expiry_date, expiry_date, status, reviewed_by, reviewed_at, created_at
            ) VALUES (
                4, 2, 'tesda_nc2', 'tesda_eim_nc2', 'Electrical Installation & Maintenance NC II', 'TESDA',
                'TESDA-EIM-2026-088', 'PRC-RME-0067890', 'verified', 'not_required',
                1, '2029-12-31', 'approved', 1, NOW(), NOW()
            )
        ");
        $stmt->execute();
        $miguelElecCertId = (int)$pdo->lastInsertId();
    } else {
        $pdo->prepare("
            UPDATE worker_certifications
            SET credential_type = 'tesda_nc2',
                regulatory_scope = 'tesda_eim_nc2',
                supervising_license_number = 'PRC-RME-0067890',
                supervision_status = 'verified',
                status = 'approved',
                expiry_date = '2029-12-31',
                requires_expiry_date = 1,
                reviewed_by = 1,
                reviewed_at = NOW()
            WHERE id = ?
        ")->execute([$miguelElecCertId]);
    }

    // 4c. HVAC
    $stmt = $pdo->prepare("SELECT id FROM worker_certifications WHERE worker_id = 4 AND category_id = 6 LIMIT 1");
    $stmt->execute();
    $miguelHvacCertId = (int)$stmt->fetchColumn();
    if ($miguelHvacCertId <= 0) {
        $stmt = $pdo->prepare("
            INSERT INTO worker_certifications (
                worker_id, category_id, credential_type, regulatory_scope, cert_name, issuing_body,
                certificate_number, environmental_clearance_status, supervision_status, requires_expiry_date,
                expiry_date, status, reviewed_by, reviewed_at, created_at
            ) VALUES (
                4, 6, 'tesda_nc2', 'tesda_rac_servicing_nc2', 'TESDA RAC Servicing (DOMRAC) NC II', 'TESDA',
                'TESDA-RAC-2026-077', 'verified', 'not_required', 1,
                '2029-12-31', 'approved', 1, NOW(), NOW()
            )
        ");
        $stmt->execute();
        $miguelHvacCertId = (int)$pdo->lastInsertId();
    } else {
        $pdo->prepare("
            UPDATE worker_certifications
            SET credential_type = 'tesda_nc2',
                regulatory_scope = 'tesda_rac_servicing_nc2',
                environmental_clearance_status = 'verified',
                status = 'approved',
                expiry_date = '2029-12-31',
                requires_expiry_date = 1,
                reviewed_by = 1,
                reviewed_at = NOW()
            WHERE id = ?
        ")->execute([$miguelHvacCertId]);
    }
    echo "✓ Miguel Plumbing, Electrical, and HVAC credentials registered and verified.\n";

    // Helper to upsert worker_services
    $upsertService = function($workerId, $catId, $status, $certId, $skills, $tools, $rate) use ($pdo) {
        $stmt = $pdo->prepare("
            INSERT INTO worker_services (
                worker_id, category_id, status, approved_cert_id, declared_skills, declared_tools,
                safety_pledged_at, hourly_rate, reviewed_by, reviewed_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, NOW(), ?, 1, NOW(), NOW()
            ) ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                approved_cert_id = VALUES(approved_cert_id),
                declared_skills = VALUES(declared_skills),
                declared_tools = VALUES(declared_tools),
                safety_pledged_at = VALUES(safety_pledged_at),
                hourly_rate = VALUES(hourly_rate),
                reviewed_by = VALUES(reviewed_by),
                reviewed_at = VALUES(reviewed_at),
                updated_at = VALUES(updated_at)
        ");
        $stmt->execute([$workerId, $catId, $status, $certId, $skills, $tools, $rate]);
    };

    $skillsData = [
        1 => [
            'skills' => 'Pipe fitting, leak diagnosis and repairs, drain unblocking, faucet and fixture replacement, toilet and bidet installation, P-trap maintenance, water pressure troubleshooting.',
            'tools' => 'Pipe wrench, adjustable basin wrench, PVC pipe cutter, plumber tape (Teflon), drain snake / auger, plunger, water pump pliers, safety goggles.'
        ],
        2 => [
            'skills' => 'Residential wiring installation & repair, convenience outlet & switch replacement, lighting fixture & ceiling fan installation, circuit breaker replacement, short-circuit troubleshooting.',
            'tools' => 'Digital multimeter, non-contact voltage tester, insulated screwdrivers (flat & Phillips), wire stripper & crimper, electrical tape, cordless drill, insulated gloves.'
        ],
        3 => [
            'skills' => 'Deep cleaning, regular home maintenance, surface sanitizing & disinfection, kitchen degreasing, bathroom & tile scrubbing, window cleaning, safe chemical handling.',
            'tools' => 'Vacuum cleaner, spin mop & bucket, microfiber cloths, scrub brushes, window squeegee, spray bottles, eco-friendly disinfectants, rubber gloves.'
        ],
        4 => [
            'skills' => 'Wood furniture repair, cabinet door adjustment and hinge replacement, wooden shelving installation, door and lock framing, baseboard and molding repair, basic sanding and finishing.',
            'tools' => 'Cordless circular saw, jigsaw, orbital sander, claw hammer, chisels, speed square, tape measure, bar clamps, safety glasses, ear protection.'
        ],
        5 => [
            'skills' => 'Interior and exterior wall painting, surface preparation, scraping, patching, primer application, trim cutting, roller finishing, clean edge caulking and staining.',
            'tools' => 'Paint rollers, roller trays, assorted bristle and angled sash brushes, extension pole, putty knives, masking / painters tape, drop cloths, sanding sponge.'
        ],
        6 => [
            'skills' => 'Split-type and window-type aircon deep cleaning, chemical wash, filter replacement, refrigerant leak detection and charging, thermostat checks, vibration damping.',
            'tools' => 'Manifold gauge set, vacuum pump, pressure washer with cleaning hood, fin comb, refrigerant recovery unit, leak detector, clamp ammeter, insulated service wrenches.'
        ],
        7 => [
            'skills' => 'Grass cutting & lawn trimming, hedge & shrub pruning, manual weeding & root removal, soil cultivation & mulching, plant repotting, garden bed edging, yard debris cleanup.',
            'tools' => 'Grass trimmer / brush cutter, hedge shears, bypass pruning shears, bolo / machete, garden rake, hand trowel, shovel, heavy-duty gardening gloves.'
        ],
        8 => [
            'skills' => 'Furniture disassembly & reassembly, protective wrapping with bubble wrap and stretch film, safe box packing, heavy lifting with ergonomic technique, vehicle cargo tie-down.',
            'tools' => 'Heavy-duty 4-wheel moving dolly, hand truck / sack trolley, ratchet tie-down straps, moving blankets, tape gun, stretch wrap, lifting straps, safety gloves.'
        ]
    ];

    // Carlos: Plumbing (1), Electrical (2), Moving (8), HVAC (6)
    $upsertService(1, 1, 'eligible', 1, $skillsData[1]['skills'], $skillsData[1]['tools'], 350.00);
    $upsertService(1, 2, 'eligible', 2, $skillsData[2]['skills'], $skillsData[2]['tools'], 350.00);
    $upsertService(1, 8, 'eligible', null, $skillsData[8]['skills'], $skillsData[8]['tools'], 400.00);
    $upsertService(1, 6, 'eligible', $carlosHvacCertId, $skillsData[6]['skills'], $skillsData[6]['tools'], 450.00);

    // Ana: House Cleaning (3), Painting (5), Gardening (7)
    $upsertService(2, 3, 'eligible', null, $skillsData[3]['skills'], $skillsData[3]['tools'], 250.00);
    $upsertService(2, 5, 'eligible', null, $skillsData[5]['skills'], $skillsData[5]['tools'], 280.00);
    $upsertService(2, 7, 'eligible', null, $skillsData[7]['skills'], $skillsData[7]['tools'], 260.00);

    // Miguel: Plumbing (1), Electrical (2), HVAC (6), Moving (8)
    $upsertService(4, 1, 'eligible', $miguelPlumbCertId, $skillsData[1]['skills'], $skillsData[1]['tools'], 450.00);
    $upsertService(4, 2, 'eligible', $miguelElecCertId, $skillsData[2]['skills'], $skillsData[2]['tools'], 450.00);
    $upsertService(4, 6, 'eligible', $miguelHvacCertId, $skillsData[6]['skills'], $skillsData[6]['tools'], 500.00);
    $upsertService(4, 8, 'eligible', null, $skillsData[8]['skills'], $skillsData[8]['tools'], 420.00);

    // Sofia: House Cleaning (3), Painting (5), Carpentry (4)
    $upsertService(3, 3, 'eligible', null, $skillsData[3]['skills'], $skillsData[3]['tools'], 300.00);
    $upsertService(3, 5, 'eligible', null, $skillsData[5]['skills'], $skillsData[5]['tools'], 320.00);
    $upsertService(3, 4, 'eligible', null, $skillsData[4]['skills'], $skillsData[4]['tools'], 350.00);

    // Elena: Gardening (7), House Cleaning (3), Painting (5)
    $upsertService(5, 7, 'eligible', null, $skillsData[7]['skills'], $skillsData[7]['tools'], 350.00);
    $upsertService(5, 3, 'eligible', null, $skillsData[3]['skills'], $skillsData[3]['tools'], 350.00);
    $upsertService(5, 5, 'eligible', null, $skillsData[5]['skills'], $skillsData[5]['tools'], 375.00);

    echo "✓ All 17 service-worker records upserted with verified eligibility status.\n\n";

    // Commit all changes atomically
    $pdo->commit();
    echo "========================================================\n";
    echo " TRANSACTION COMMITTED SUCCESSFULLY!\n";
    echo "========================================================\n\n";

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "ERROR during activation: " . $e->getMessage() . "\n";
    exit(1);
}

// Final Live Verification
echo "=== POST-ACTIVATION ELIGIBILITY AUDIT ===\n\n";
$targets = [
    'Carlos' => [
        'profile_id' => 1,
        'categories' => [1 => 'Plumbing', 2 => 'Electrical', 8 => 'Moving', 6 => 'HVAC']
    ],
    'Ana' => [
        'profile_id' => 2,
        'categories' => [3 => 'House Cleaning', 5 => 'Painting', 7 => 'Gardening']
    ],
    'Miguel' => [
        'profile_id' => 4,
        'categories' => [1 => 'Plumbing', 2 => 'Electrical', 6 => 'HVAC', 8 => 'Moving']
    ],
    'Sofia' => [
        'profile_id' => 3,
        'categories' => [3 => 'House Cleaning', 5 => 'Painting', 4 => 'Carpentry']
    ],
    'Elena' => [
        'profile_id' => 5,
        'categories' => [7 => 'Gardening', 3 => 'House Cleaning', 5 => 'Painting']
    ]
];

$allPassed = true;
foreach ($targets as $workerName => $info) {
    echo "Worker: {$workerName} (Profile ID: {$info['profile_id']})\n";
    foreach ($info['categories'] as $catId => $catName) {
        $res = $svc->evaluateCategoryEligibility($info['profile_id'], $catId);
        $statusStr = $res['eligible'] ? "✓ ELIGIBLE" : "✗ NOT ELIGIBLE ({$res['reason']})";
        echo "  - Cat {$catId} ({$catName}): {$statusStr}\n";
        if (!$res['eligible']) $allPassed = false;
    }
    echo "\n";
}

if ($allPassed) {
    echo "VERIFICATION PASSED: All 17 demo services are now 100% eligible for booking and discovery!\n";
} else {
    echo "VERIFICATION WARNING: Some services did not pass eligibility checks.\n";
}

