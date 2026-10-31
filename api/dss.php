<?php
/**
 * DSS Agent — Worker Ranking API
 * GET /api/dss.php?lat=XX&lng=XX&category=X
 *
 * Scoring formula:
 *   score = (rating × 0.4) + (proximity × 0.4) + (availability × 0.2)
 *
 * Public discovery only uses a worker-defined saved service-area location.
 * Booking-specific live GPS is served separately after travel starts.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/WorkerRecommendationRanker.php';

// Public exploration is allowed for discovery; private phone numbers are redacted for guests.

ob_start();
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

$rawLat = (float)($_GET['lat'] ?? 0);
$rawLng = (float)($_GET['lng'] ?? 0);
$isOutsideBacolod = false;

// Server-side Bacolod City Boundary Validation
if ($rawLat && $rawLng) {
    if (!isWithinBacolodBoundary($rawLat, $rawLng)) {
        $isOutsideBacolod = true;
        // Snap calculation reference to Bacolod City center
        $lat = BACOLOD_LAT;
        $lng = BACOLOD_LNG;
    } else {
        $lat = $rawLat;
        $lng = $rawLng;
    }
} else {
    $lat = BACOLOD_LAT;
    $lng = BACOLOD_LNG;
}

$sortMode = strtolower(trim($_GET['sort'] ?? 'recommended'));
$allowedSorts = ['recommended', 'rating', 'distance', 'price_low', 'price_high'];
if (!in_array($sortMode, $allowedSorts, true)) {
    $sortMode = 'recommended';
}

$pdo = getDB();

// Build query — filter by categories if provided, otherwise return all eligible verified Bacolod workers
$cats = $_GET['categories'] ?? ($_GET['category'] ?? '');
$catIds = array_filter(array_map('intval', explode(',', (string)$cats)));

$params = [];
if (!empty($catIds)) {
    $placeholders = implode(',', array_fill(0, count($catIds), '?'));
    $joinWs = "JOIN worker_services ws ON ws.worker_id = wp.id AND ws.category_id IN ($placeholders)
               JOIN categories dss_category ON dss_category.id=ws.category_id AND dss_category.is_active=1";
    $matchedSkillsSelect = "COUNT(DISTINCT dss_category.id) AS matched_skills_count";
    $params = $catIds;
} else {
    $joinWs = "LEFT JOIN worker_services ws ON ws.worker_id = wp.id";
    $joinWs .= " LEFT JOIN categories dss_category ON dss_category.id=ws.category_id AND dss_category.is_active=1";
    $matchedSkillsSelect = "COUNT(DISTINCT dss_category.id) AS matched_skills_count";
}

// ── Visibility filter ─────────────────────────────────────────
// Workers are visible when they have ANY valid location (live GPS OR saved service location).
// is_available is NO LONGER a visibility gate — it only affects the DSS score and status badge.
// The optional ?available=1 query param is kept for backwards compatibility.
$availFilter = $_GET['available'] ?? ($_GET['is_available'] ?? '');
$whereAvail  = ($availFilter === '1') ? "AND wp.is_available = 1" : "";

$sql = "
    SELECT u.id, u.name, u.avatar,
           wp.bio, wp.hourly_rate,
           COALESCE((SELECT ROUND(AVG(r.rating), 2) FROM reviews r WHERE r.worker_id = u.id AND r.is_hidden = 0), wp.avg_rating, 0.00) AS avg_rating,
           (SELECT COUNT(*) FROM bookings b WHERE b.worker_id = u.id AND b.status = 'completed') AS total_jobs,
           wp.is_available,
           wp.accepts_advance_booking,
           wp.service_lat, wp.service_lng,
           wp.service_radius_km,
           wp.experience_years, wp.certifications,
           u.is_verified,
           EXISTS(
               SELECT 1 FROM bookings b
               WHERE b.worker_id = u.id
                 AND b.status IN ('arrived', 'in_progress')
           ) AS is_busy,
           $matchedSkillsSelect,
           (SELECT COUNT(*) FROM reviews WHERE worker_id = u.id AND is_hidden = 0) AS review_count
    FROM users u
    JOIN worker_profiles wp ON wp.user_id = u.id
    $joinWs
    WHERE u.role='worker' AND u.is_active = 1 AND u.is_verified = 1 AND u.email_verified_at IS NOT NULL
      AND wp.service_lat IS NOT NULL AND wp.service_lng IS NOT NULL
      $whereAvail
    GROUP BY u.id
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$workers = $stmt->fetchAll();

// ── Haversine distance ──────────────────────────────────────
function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $R = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat/2)**2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2)**2;
    return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
}

// ── Score each worker ────────────────────────────────────────
// Bacolod City exclusive service zone: workers accept jobs anywhere in the city boundary
$scored = [];
$cityCoverageKm = 25.0; // Bacolod City extent

$wRating = defined('DSS_WEIGHT_RATING') ? (float)DSS_WEIGHT_RATING : 0.40;
$wProx   = defined('DSS_WEIGHT_PROXIMITY') ? (float)DSS_WEIGHT_PROXIMITY : 0.40;
$wAvail  = defined('DSS_WEIGHT_AVAILABILITY') ? (float)DSS_WEIGHT_AVAILABILITY : 0.20;
$bayesianM = defined('DSS_BAYESIAN_M') ? (float)DSS_BAYESIAN_M : 3.0;
$bayesianPrior = defined('DSS_BAYESIAN_PRIOR') ? (float)DSS_BAYESIAN_PRIOR : 3.5;

$reqDate = trim($_GET['date'] ?? '');
$reqSlot = trim($_GET['slot'] ?? ($_GET['time_slot'] ?? ''));
$appointmentValidator = new AppointmentValidator($pdo);

foreach ($workers as $w) {
    $isOnline = (bool)$w['is_available'];
    $acceptsAdvanceBooking = $w['accepts_advance_booking'] !== null
        ? (bool)$w['accepts_advance_booking']
        : null;
    if (!AppointmentValidator::isBookableByAvailability($isOnline, $acceptsAdvanceBooking)) {
        continue;
    }

    // Schedule Paradox Filter: Ensure worker is actively available for the selected appointment slot
    if (!empty($reqDate) && !empty($reqSlot) && $reqSlot !== 'immediate') {
        $slotTime = strlen($reqSlot) === 5 ? ($reqSlot . ':00') : $reqSlot;
        $scheduledAt = $reqDate . ' ' . $slotTime;
        $validation = $appointmentValidator->validateAppointment((int)$w['id'], $scheduledAt, [
            'for_slot_view' => true,
            'lat'           => $lat,
            'lng'           => $lng,
        ]);
        if (!$validation['valid']) {
            continue; // Exclude worker due to conflict, past time, or unavailability
        }
    }

    $savedLocationValid = $w['service_lat'] !== null && $w['service_lng'] !== null
        && isWithinBacolodBoundary((float)$w['service_lat'], (float)$w['service_lng']);

    if (!$savedLocationValid) {
        continue;
    }
    $mapLat = (float)$w['service_lat'];
    $mapLng = (float)$w['service_lng'];
    $locationType = 'saved';

    $dist = haversine($lat, $lng, $mapLat, $mapLng);

    // Enforce worker-defined service radius (NULL or 0 = no limit)
    $radiusKm = (isset($w['service_radius_km']) && $w['service_radius_km'] !== null) ? (float)$w['service_radius_km'] : 0.0;
    if ($radiusKm > 0 && $dist > $radiusKm) {
        continue; // Outside worker's active operating radius
    }

    $n = (int)($w['review_count'] ?? 0);
    $rawAvg = (float)($w['avg_rating'] ?? 0.0);
    $isBusy = (bool)$w['is_busy'];
    $scoreComponents = WorkerRecommendationRanker::score(
        $rawAvg,
        $n,
        $dist,
        $isOnline,
        $isBusy,
        $wRating,
        $wProx,
        $wAvail,
        $bayesianM,
        $bayesianPrior,
        $cityCoverageKm
    );
    $bayesianRating = $scoreComponents['bayesian_rating'];
    $ratingScore = $scoreComponents['rating_score'];
    $proximityScore = $scoreComponents['proximity_score'];
    $availScore = $scoreComponents['availability_score'];
    $finalScore = $scoreComponents['final_score'];

    // Derive human-readable status label
    if ($isBusy) {
        $statusLabel = 'Busy — Book for Another Date';
    } elseif ($isOnline) {
        $statusLabel = 'Online — Available';
    } elseif ((bool)($w['accepts_advance_booking'] ?? 1)) {
        $statusLabel = 'Offline — Advance Booking';
    } else {
        $statusLabel = 'Unavailable — Not Accepting Bookings';
    }

    // Generate explainability match reasons (chips)
    $matchReasons = [];
    if ($dist <= 1.0) {
        $matchReasons[] = 'Under 1 km straight-line';
    } elseif ($dist <= 3.0) {
        $matchReasons[] = 'Nearby (' . round($dist, 1) . ' km straight-line)';
    } else {
        $matchReasons[] = 'Within radius (' . round($dist, 1) . ' km straight-line)';
    }

    if ($n >= 5 && $rawAvg >= 4.5) {
        $matchReasons[] = 'Top Rated (' . number_format($rawAvg, 1) . ' ★, ' . $n . ' reviews)';
    } elseif ($n === 0) {
        $matchReasons[] = 'New Verified Provider';
    } else {
        $matchReasons[] = number_format($rawAvg, 1) . ' ★ (' . $n . ' ' . ($n === 1 ? 'review' : 'reviews') . ')';
    }

    // Real jobs completed chip
    $completedJobs = (int)($w['total_jobs'] ?? 0);
    if ($completedJobs > 0) {
        $matchReasons[] = $completedJobs . ' ' . ($completedJobs === 1 ? 'job completed' : 'jobs completed');
    }

    if ($isOnline && !$isBusy) {
        $matchReasons[] = 'Available now for instant booking';
    } elseif ($isBusy) {
        $matchReasons[] = 'Currently on another job';
    } elseif ((bool)($w['accepts_advance_booking'] ?? 1)) {
        $matchReasons[] = 'Accepts advance booking';
    }

    $expYears = (int)($w['experience_years'] ?? 0);
    if ($expYears >= 2) {
        $matchReasons[] = $expYears . '+ yrs experience';
    }

    // Weighted points summing to match percentage (0 - 100%)
    $ratingPts = round($ratingScore * $wRating * 100, 1);
    $proxPts   = round($proximityScore * $wProx * 100, 1);
    $availPts  = round($availScore * $wAvail * 100, 1);
    $matchPct  = (int)round($finalScore * 100);

    $scoreBreakdown = [
        'rating'          => round($ratingScore, 4),
        'proximity'       => round($proximityScore, 4),
        'availability'    => round($availScore, 4),
        'final_score'     => round($finalScore, 4),
        'match_pct'       => $matchPct,
        'points'          => [
            'rating'       => $ratingPts,
            'proximity'    => $proxPts,
            'availability' => $availPts,
            'total'        => $matchPct
        ],
        'weights'         => [
            'rating'       => (int)($wRating * 100),
            'proximity'    => (int)($wProx * 100),
            'availability' => (int)($wAvail * 100)
        ],
        'bayesian_rating' => round($bayesianRating, 2),
        'raw_avg_rating'  => round($rawAvg, 2),
        'review_count'    => $n,
        'distance_km'     => round($dist, 2),
        'radius_km'       => $radiusKm > 0 ? $radiusKm : null
    ];

    $scored[] = array_merge($w, [
        'map_lat'         => $mapLat,
        'map_lng'         => $mapLng,
        'location_type'   => $locationType,
        'is_online'       => $isOnline,
        'is_busy'         => $isBusy,
        'status_label'    => $statusLabel,
        'distance_km'     => round($dist, 2),
        'score'           => round($finalScore, 4),
        'bayesian_rating' => round($bayesianRating, 2),
        'score_breakdown' => $scoreBreakdown,
        'match_reasons'   => $matchReasons,
    ]);
}

WorkerRecommendationRanker::sort($scored, $sortMode);

$allSkillsByWorker       = [];
$reviewBreakdownByWorker = [];
$recentReviewsByWorker   = [];
$portfolioByWorker       = [];
$certificationsByWorker  = [];

if ($scored) {
    $workerIds    = array_values(array_unique(array_map(fn($worker) => (int)$worker['id'], $scored)));
    $placeholders = implode(',', array_fill(0, count($workerIds), '?'));

    // 1. Batch fetch skills
    $skillsStmt = $pdo->prepare("SELECT wp.user_id, c.id, c.name, c.icon
        FROM worker_services ws
        JOIN worker_profiles wp ON wp.id = ws.worker_id
        JOIN categories c ON c.id = ws.category_id AND c.is_active=1
        WHERE wp.user_id IN ($placeholders)
        ORDER BY c.name");
    $skillsStmt->execute($workerIds);
    foreach ($skillsStmt->fetchAll() as $skill) {
        $allSkillsByWorker[(int)$skill['user_id']][] = [
            'id' => (int)$skill['id'],
            'name' => $skill['name'],
            'icon' => $skill['icon'],
        ];
    }

    // 2. Batch fetch review ratings breakdown
    $rbStmt = $pdo->prepare("SELECT worker_id, 
        AVG(punctuality_rating) AS punctuality_rating, 
        AVG(quality_rating) AS quality_rating, 
        AVG(communication_rating) AS communication_rating 
        FROM reviews 
        WHERE worker_id IN ($placeholders) AND is_hidden = 0 
        GROUP BY worker_id");
    $rbStmt->execute($workerIds);
    foreach ($rbStmt->fetchAll() as $rb) {
        $reviewBreakdownByWorker[(int)$rb['worker_id']] = [
            'punctuality'   => $rb['punctuality_rating']   ? round((float)$rb['punctuality_rating'], 1)   : null,
            'quality'       => $rb['quality_rating']       ? round((float)$rb['quality_rating'], 1)       : null,
            'communication' => $rb['communication_rating'] ? round((float)$rb['communication_rating'], 1) : null,
        ];
    }

    // 3. Batch fetch recent reviews (up to 3 per worker)
    $rrStmt = $pdo->prepare("SELECT r.id, r.worker_id, r.rating, r.comment, r.worker_reply, r.created_at, u.name AS customer_name 
        FROM reviews r 
        JOIN users u ON u.id = r.customer_id 
        WHERE r.worker_id IN ($placeholders) AND r.is_hidden = 0 
        ORDER BY r.created_at DESC");
    $rrStmt->execute($workerIds);
    foreach ($rrStmt->fetchAll() as $rr) {
        $wid = (int)$rr['worker_id'];
        if (!isset($recentReviewsByWorker[$wid])) {
            $recentReviewsByWorker[$wid] = [];
        }
        if (count($recentReviewsByWorker[$wid]) < 3) {
            $recentReviewsByWorker[$wid][] = [
                'id'           => $rr['id'],
                'rating'       => $rr['rating'],
                'comment'      => $rr['comment'],
                'worker_reply' => $rr['worker_reply'],
                'created_at'   => $rr['created_at'],
                'customer_name'=> $rr['customer_name'],
            ];
        }
    }

    // 4. Batch fetch portfolio images
    $portStmt = $pdo->prepare("SELECT pi.id, pi.file_path, wp.user_id 
        FROM portfolio_images pi
        JOIN worker_profiles wp ON wp.id = pi.worker_id
        WHERE wp.user_id IN ($placeholders) AND pi.status = 'approved' 
        ORDER BY pi.created_at DESC");
    $portStmt->execute($workerIds);
    foreach ($portStmt->fetchAll() as $pi) {
        $portfolioByWorker[(int)$pi['user_id']][] = 'api/serve_document.php?type=portfolio&id=' . (int)$pi['id'];
    }

    // 5. Batch fetch verified certifications
    $certStmt = $pdo->prepare("SELECT wc.cert_name, wc.issuing_body, wc.category_id, wp.user_id 
        FROM worker_certifications wc
        JOIN worker_profiles wp ON wp.id = wc.worker_id
        WHERE wp.user_id IN ($placeholders) AND wc.status = 'approved' 
        ORDER BY wc.created_at DESC");
    $certStmt->execute($workerIds);
    foreach ($certStmt->fetchAll() as $wc) {
        $certificationsByWorker[(int)$wc['user_id']][] = [
            'cert_name'   => $wc['cert_name'],
            'issuing_body'=> $wc['issuing_body'],
            'category_id' => $wc['category_id'],
        ];
    }
}

$result = array_map(function($w) use ($allSkillsByWorker, $reviewBreakdownByWorker, $recentReviewsByWorker, $portfolioByWorker, $certificationsByWorker) {
    $avatarUrl = null;
    if (!empty($w['avatar'])) {
        $av = $w['avatar'];
        if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
            $avatarUrl = $av;
        } elseif (str_starts_with($av, 'assets/')) {
            $avatarUrl = BASE_URL . '/' . $av;
        } else {
            $avatarUrl = BASE_URL . '/assets/uploads/avatars/' . $av;
        }
    }

    $isOnline              = (bool)$w['is_online'];
    $isBusy                = (bool)$w['is_busy'];
    $acceptsAdvanceBooking = (bool)($w['accepts_advance_booking'] ?? 1);

    return [
        'id'                     => (int)$w['id'],
        'name'                   => $w['name'],
        'avatar'                 => $avatarUrl,
        'is_verified'            => (bool)($w['is_verified'] ?? 1),
        'phone'                  => null,
        'bio'                    => $w['bio'],
        'hourly_rate'            => (float)$w['hourly_rate'],
        'rate_badge'             => ((int)($w['is_verified'] ?? 0) === 1) ? 'Verified Pro' : null,
        'avg_rating'             => (float)$w['avg_rating'],
        'review_count'           => (int)($w['review_count'] ?? 0),
        'total_jobs'             => (int)$w['total_jobs'],
        'experience'             => (int)($w['experience_years'] ?? 0),
        // Availability — online flag is separate from map visibility
        'is_available'           => $isOnline,   // kept for backwards compat with existing JS
        'is_online'              => $isOnline,   // explicit alias
        'is_busy'                => $isBusy,
        'can_book_immediate'     => $isOnline && !$isBusy,
        'accepts_advance_booking'=> $acceptsAdvanceBooking,
        'status_label'           => $w['status_label'],
        // Public discovery exposes the saved service-area pin only, never current GPS.
        'lat'                    => $w['map_lat'],
        'lng'                    => $w['map_lng'],
        'location_type'           => 'saved',
        'service_area'           => 'Bacolod City',
        'service'                => count($allSkillsByWorker[(int)$w['id']] ?? []) > 1 ? 'Multiple Services' : (($allSkillsByWorker[(int)$w['id']] ?? [])[0]['name'] ?? 'Worker'),
        'service_icon'           => ($allSkillsByWorker[(int)$w['id']] ?? [])[0]['icon'] ?? 'wrench',
        'all_skills'             => $allSkillsByWorker[(int)$w['id']] ?? [],
        'matched_skills_count'   => (int)($w['matched_skills_count'] ?? 0),
        'distance_km'            => $w['distance_km'],
        'score'                  => $w['score'],
        'rating'                 => $w['avg_rating'],
        'bayesian_rating'        => $w['bayesian_rating'],
        'score_breakdown'        => $w['score_breakdown'],
        'match_reasons'          => $w['match_reasons'],
        'review_breakdown'       => $reviewBreakdownByWorker[(int)$w['id']] ?? [
            'punctuality'   => null,
            'quality'       => null,
            'communication' => null,
        ],
        'recent_reviews'         => $recentReviewsByWorker[(int)$w['id']] ?? [],
        'portfolio'              => $portfolioByWorker[(int)$w['id']] ?? [],
        'certifications'         => $certificationsByWorker[(int)$w['id']] ?? [],
    ];
}, $scored);

if (ob_get_length()) {
    ob_clean();
}

echo json_encode([
    'workers'              => $result,
    'count'                => count($result),
    'lat'                  => $lat,
    'lng'                  => $lng,
    'service_area'         => BACOLOD_SERVICE_AREA_NAME,
    'outside_service_area' => $isOutsideBacolod,
    'bacolod_polygon'      => getBacolodBoundaryPolygon(),
    'sort'                 => $sortMode,
    'dss_weights'          => [
        'rating'       => $wRating,
        'proximity'    => $wProx,
        'availability' => $wAvail,
        'bayesian_m'   => $bayesianM,
        'bayesian_prior' => $bayesianPrior,
    ],
]);
