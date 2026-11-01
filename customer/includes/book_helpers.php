<?php
/**
 * FixItPro — Customer Booking Page Helpers
 * Extracted from customer/book.php to keep the page controller thin.
 * Handles: visitor preservation, confirmed state, booking submission,
 * pre-selected worker/category lookup, and address prefill.
 */

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/classes/BookingService.php';

// ── Bacolod City barangays list ─────────────────────────────────
$bacolod_barangays = [
  'Alangilan', 'Alijis', 'Banago', 'Bata', 'Cabug',
  'Estefania', 'Felisa', 'Granada', 'Handumanan',
  'Mandalagan', 'Mansilingan', 'Montevista', 'Pahanocoy',
  'Punta Taytay', 'Singcang-Airport', 'Sum-ag', 'Taculing',
  'Tangub', 'Villamonte', 'Vista Alegre',
  'Barangay 1', 'Barangay 2', 'Barangay 3', 'Barangay 4', 'Barangay 5',
  'Barangay 6', 'Barangay 7', 'Barangay 8', 'Barangay 9', 'Barangay 10',
  'Barangay 11', 'Barangay 12', 'Barangay 13', 'Barangay 14', 'Barangay 15',
  'Barangay 16', 'Barangay 17', 'Barangay 18', 'Barangay 19', 'Barangay 20',
  'Barangay 21', 'Barangay 22', 'Barangay 23', 'Barangay 24', 'Barangay 25',
  'Barangay 26', 'Barangay 27', 'Barangay 28', 'Barangay 29', 'Barangay 30',
  'Barangay 31', 'Barangay 32', 'Barangay 33', 'Barangay 34', 'Barangay 35',
  'Barangay 36', 'Barangay 37', 'Barangay 38', 'Barangay 39', 'Barangay 40',
  'Barangay 41',
];

// ── 1. Visitor Preservation Check ────────────────────────────────
// If unauthenticated, preserve the selected worker/category and redirect to login/register
if (!isLoggedIn()) {
    $workerId = (int)($_GET['worker_id'] ?? 0);
    $catId    = (int)($_GET['category'] ?? ($_GET['category_id'] ?? 0));
    if ($workerId || $catId) {
        $_SESSION['pending_booking'] = [
            'worker_id'   => $workerId ?: null,
            'category_id' => $catId ?: null,
        ];
    }
    $query = http_build_query(array_filter([
        'worker_id' => $workerId ?: null,
        'category'  => $catId ?: null,
    ]));
    $_SESSION['redirect_after_login'] = BASE_URL . '/customer/book.php' . ($query ? '?' . $query : '');
    flash('info', 'Please sign in or create a customer account to complete your booking.');
    redirect('/login.php');
}

requireLogin(ROLE_CUSTOMER);
$user = getCurrentUser();
$pdo  = getDB();

$categories  = $pdo->query('SELECT * FROM categories WHERE is_active=1')->fetchAll();
$validCategoryIds = array_map(static fn($category) => (int)$category['id'], $categories);
$error = '';

if (!$user['email_verified_at']) {
    $error = 'Please verify your email before booking a service.';
}

// ── 2. Handle Confirmed State Display ────────────────────────────
$confirmedBookingId = (int)($_GET['booking_id'] ?? 0);
$confirmedBooking   = null;
if ($confirmedBookingId > 0 && isset($_GET['confirmed']) && $_GET['confirmed'] === '1') {
    $confStmt = $pdo->prepare("
        SELECT b.*, 
               w.name AS worker_name, w.avatar AS worker_avatar, w.phone AS worker_phone, w.is_verified AS worker_is_verified,
               b.hourly_rate_snapshot AS hourly_rate, wp.avg_rating, wp.total_jobs,
               c.name AS category_name
        FROM bookings b
        JOIN users w ON w.id = b.worker_id
        LEFT JOIN worker_profiles wp ON wp.user_id = w.id
        LEFT JOIN categories c ON c.id = b.category_id
        WHERE b.id = ? AND b.customer_id = ?
    ");
    $confStmt->execute([$confirmedBookingId, $user['id']]);
    $confirmedBooking = $confStmt->fetch();
    if ($confirmedBooking) {
        $av = $confirmedBooking['worker_avatar'] ?? '';
        if ($av) {
            if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
                $confirmedBooking['avatar_url'] = $av;
            } elseif (str_starts_with($av, 'assets/')) {
                $confirmedBooking['avatar_url'] = BASE_URL . '/' . $av;
            } else {
                $confirmedBooking['avatar_url'] = BASE_URL . '/assets/uploads/avatars/' . $av;
            }
        } else {
            $confirmedBooking['avatar_url'] = null;
        }
    }
}

// ── 3. Handle Final Booking Submission ───────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'confirm_booking') {
    verifyCsrf();

    if (!$user['email_verified_at']) {
        $error = 'Please verify your email before booking a service.';
    } else {
        $submittedIdempotencyToken = trim($_POST['idempotency_token'] ?? '');
        // Gracefully absorb duplicate concurrent clicks using session idempotency record
        if (!empty($submittedIdempotencyToken) && isset($_SESSION['last_submitted_booking']) && $_SESSION['last_submitted_booking']['token'] === $submittedIdempotencyToken) {
            $existingBookingId = (int)$_SESSION['last_submitted_booking']['booking_id'];
            redirect('/customer/book.php?confirmed=1&booking_id=' . $existingBookingId);
        }

        $workerId    = (int)($_POST['worker_id'] ?? 0);
        $catId       = (int)($_POST['category_id'] ?? 0);
        $scheduled   = trim($_POST['scheduled_at'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $street      = trim($_POST['street'] ?? '');
        $barangay    = trim($_POST['barangay'] ?? '');
        $zone        = trim($_POST['zone'] ?? '');
        $house       = trim($_POST['address'] ?? '');
        $lat         = !empty($_POST['lat']) ? (float)$_POST['lat'] : null;
        $lng         = !empty($_POST['lng']) ? (float)$_POST['lng'] : null;
        // Confirmation is meaningful only for supplied map coordinates, never the fallback below.
        $destinationConfirmed = ($_POST['destination_confirmed'] ?? '') === '1'
            && is_numeric($_POST['lat'] ?? null) && is_numeric($_POST['lng'] ?? null)
            && ArrivalPolicy::coordinates($lat, $lng);

        // Fallback geocoding: If pin wasn't placed, use predefined Bacolod Barangay coordinates
        if (($lat === null || $lng === null) && !empty($barangay) && function_exists('getBacolodBarangayCoordinates')) {
            $brgyCoords = getBacolodBarangayCoordinates();
            if (isset($brgyCoords[$barangay])) {
                $lat = (float)$brgyCoords[$barangay][0];
                $lng = (float)$brgyCoords[$barangay][1];
            }
        }
        $photoFile   = $_FILES['job_photo'] ?? null;
        $isAdvance   = !empty($_POST['is_advance_booking']) ? true : false;

        $combinedAddress = trim(implode(', ', array_filter([
            $house,
            $street,
            $zone,
            $barangay,
            'Bacolod City'
        ], fn($value) => $value !== '')));

        if (!in_array($barangay, $bacolod_barangays, true)) {
          $error = 'Choose a valid Bacolod City barangay for the service address.';
        } elseif (!$workerId || !$catId || !$scheduled || !$combinedAddress || mb_strlen($description) < 5) {
          $error = 'Please provide a detailed description of the work, service address, schedule slot, worker, and service.';
        } else {
            $bookingService = new BookingService($pdo, (int)$user['id'], ROLE_CUSTOMER);
            try {
                $created = $bookingService->createBooking(
                    (int)$user['id'],
                    $workerId,
                    $catId,
                    $scheduled,
                    $description,
                    $combinedAddress,
                    $lat,
                    $lng,
                    $photoFile,
                    $isAdvance,
                    $_POST['duration_hours'] ?? null,
                    $destinationConfirmed
                );

                // Record idempotency receipt to absorb duplicate requests
                if (!empty($submittedIdempotencyToken)) {
                    $_SESSION['last_submitted_booking'] = [
                        'token'      => $submittedIdempotencyToken,
                        'booking_id' => $created['booking_id'],
                        'time'       => time(),
                    ];
                }
                $_SESSION['booking_idempotency_token'] = bin2hex(random_bytes(16));

                // Clear visitor pending booking session
                unset($_SESSION['pending_booking']);

                if (!empty($created['is_advance_booking'])) {
                    flash('success', 'Advance booking request submitted! The worker is offline and will review and confirm your request when they log in.');
                } else {
                    flash('success', 'Booking submitted successfully! Waiting for the worker to confirm.');
                }
                redirect('/customer/book.php?confirmed=1&booking_id=' . $created['booking_id']);
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
}

// ── 3b. Check for Pre-selected Worker or Category ────────────────
$preWorkerId = (int)($_GET['worker_id'] ?? ($_POST['worker_id'] ?? ($_SESSION['pending_booking']['worker_id'] ?? 0)));
$preCatId    = (int)($_GET['category'] ?? ($_GET['category_id'] ?? ($_POST['category_id'] ?? ($_SESSION['pending_booking']['category_id'] ?? 0))));
if (!in_array($preCatId, $validCategoryIds, true)) {
  $preCatId = 0;
}

$preselectedWorker = null;
if ($preWorkerId > 0) {
    $pwStmt = $pdo->prepare("
         SELECT u.id, wp.id AS worker_profile_id, u.name, u.avatar, u.is_verified, u.email_verified_at, wp.hourly_rate, wp.minimum_billable_hours, wp.avg_rating, wp.total_jobs, wp.bio, wp.experience_years, wp.is_available, wp.accepts_advance_booking, wp.service_lat, wp.service_lng,
           EXISTS(SELECT 1 FROM bookings b WHERE b.worker_id=u.id AND b.status IN ('arrived','in_progress')) AS is_busy,
               (SELECT COUNT(*) FROM reviews WHERE worker_id=u.id AND is_hidden=0) AS review_count,
               (SELECT GROUP_CONCAT(c.name SEPARATOR ', ') FROM worker_services ws JOIN categories c ON c.id=ws.category_id WHERE ws.worker_id=wp.id) AS services_names,
               (SELECT GROUP_CONCAT(c.id) FROM worker_services ws JOIN categories c ON c.id=ws.category_id WHERE ws.worker_id=wp.id) AS services_ids,
               (SELECT MIN(c.id) FROM worker_services ws JOIN categories c ON c.id=ws.category_id WHERE ws.worker_id=wp.id) AS default_cat_id
        FROM users u
        JOIN worker_profiles wp ON wp.user_id = u.id
        WHERE u.id = ? AND u.role = 'worker' AND u.is_active = 1 AND u.is_verified = 1 AND u.email_verified_at IS NOT NULL
    ");
    $pwStmt->execute([$preWorkerId]);
    $preselectedWorker = $pwStmt->fetch();
    if ($preselectedWorker && !AppointmentValidator::isBookableByAvailability(
        (bool)$preselectedWorker['is_available'],
        $preselectedWorker['accepts_advance_booking'] !== null
            ? (bool)$preselectedWorker['accepts_advance_booking']
            : null
    )) {
      $preselectedWorker = null;
    }
    if ($preselectedWorker) {
      $workerIsOnline = (bool)$preselectedWorker['is_available'];
      $workerIsBusy = (bool)$preselectedWorker['is_busy'];
      $workerAcceptsAdvance = (bool)($preselectedWorker['accepts_advance_booking'] ?? 0);
      $preselectedWorker['status_label'] = $workerIsBusy
        ? 'Busy — Book for Another Date'
        : ($workerIsOnline ? 'Online — Available' : ($workerAcceptsAdvance ? 'Offline — Advance Booking' : 'Unavailable — Not Accepting Bookings'));
      $hasSavedLocation = $preselectedWorker['service_lat'] !== null && $preselectedWorker['service_lng'] !== null
        && isWithinBacolodBoundary((float)$preselectedWorker['service_lat'], (float)$preselectedWorker['service_lng']);
      $preselectedWorker['lat'] = $hasSavedLocation ? (float)$preselectedWorker['service_lat'] : null;
      $preselectedWorker['lng'] = $hasSavedLocation ? (float)$preselectedWorker['service_lng'] : null;
      $preselectedWorker['location_type'] = $hasSavedLocation ? 'saved' : 'unset';
        $av = $preselectedWorker['avatar'] ?? '';
        if ($av) {
            if (str_starts_with($av, 'http://') || str_starts_with($av, 'https://')) {
                $preselectedWorker['avatar_url'] = $av;
            } elseif (str_starts_with($av, 'assets/')) {
                $preselectedWorker['avatar_url'] = BASE_URL . '/' . $av;
            } else {
                $preselectedWorker['avatar_url'] = BASE_URL . '/assets/uploads/avatars/' . $av;
            }
        } else {
            $preselectedWorker['avatar_url'] = null;
        }
    }

  if ($preWorkerId > 0 && !$preselectedWorker) {
    $error = 'That worker is no longer eligible for booking. Please select another verified worker.';
    $preWorkerId = 0;
  }
  if ($preselectedWorker) {
    // If no service category was specified in the URL but the worker only offers one service, automatically select it
    if ($preCatId === 0 && !empty($preselectedWorker['default_cat_id']) && !str_contains($preselectedWorker['services_ids'] ?? '', ',')) {
      $preCatId = (int)$preselectedWorker['default_cat_id'];
    }

    if ($preCatId > 0) {
      $selectedServiceStmt = $pdo->prepare('SELECT 1 FROM worker_services WHERE worker_id = ? AND category_id = ? LIMIT 1');
      $selectedServiceStmt->execute([(int)$preselectedWorker['worker_profile_id'], $preCatId]);
      if (!$selectedServiceStmt->fetchColumn()) {
        $error = 'This worker does not offer the selected service. Choose another worker who offers it, or change the service.';
        $preselectedWorker = null;
        $preWorkerId = 0;
      }
    }
  }
}

// ── Address Prefill from Customer Profile ────────────────────────
$userSavedAddress = trim($user['address'] ?? '');
$prefillBarangay  = '';
$prefillStreet    = '';
$prefillZone      = '';
$prefillHouse     = '';

if ($userSavedAddress !== '') {
    foreach ($bacolod_barangays as $brgy) {
        if (stripos($userSavedAddress, $brgy) !== false) {
            $prefillBarangay = $brgy;
            break;
        }
    }
    $cleanStreet = $userSavedAddress;
    if ($prefillBarangay !== '') {
        $cleanStreet = preg_replace('/\b' . preg_quote($prefillBarangay, '/') . '\b/i', '', $cleanStreet);
    }
    $cleanStreet = preg_replace('/\b(bacolod(\s+city)?|negros(\s+occidental)?|philippines)\b/i', '', $cleanStreet);
    $cleanStreet = trim(preg_replace('/[,\s]+/', ' ', $cleanStreet), " ,-");
    $prefillStreet = $cleanStreet;
}

$pageTitle = 'Book a Service';
