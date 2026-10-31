<?php
// ============================================================
// FixItPro2 — Global Configuration
// ============================================================

define('BASE_PATH', dirname(__DIR__));

// Timezone — Philippines Standard Time (UTC+8)
date_default_timezone_set('Asia/Manila');

// Load local overrides early so they can define app URLs, DB_PORT, OAuth redirects, and credentials
$localConfig = __DIR__ . '/config.local.php';
if (file_exists($localConfig)) {
    require_once $localConfig;
}

if (!defined('BASE_URL')) define('BASE_URL', '/Skilledworkers2');
if (!defined('APP_ENV')) define('APP_ENV', 'production');
require_once __DIR__ . '/app_url.php';

// Database Configuration
if (!defined('DB_HOST')) define('DB_HOST', '127.0.0.1');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'skilledworkers');
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', '');
if (!defined('DB_PORT')) define('DB_PORT', getenv('DB_PORT') ? (int)getenv('DB_PORT') : 3307);

// Site Info
define('SITE_NAME', 'FixItPro');
define('SITE_TAGLINE', 'Find Skilled Workers Near You — Instantly');
if (!defined('LEGAL_CONTACT_EMAIL')) define('LEGAL_CONTACT_EMAIL', 'privacy-contact@example.invalid');

// Bacolod City Geographic Operating Boundary
define('BACOLOD_LAT', 10.6765);
define('BACOLOD_LNG', 122.9509);
define('BACOLOD_SERVICE_AREA_NAME', 'Bacolod City, Negros Occidental');

// Nominatim Reverse Geocoding Configuration (per OpenStreetMap usage policy)
if (!defined('NOMINATIM_EMAIL'))   define('NOMINATIM_EMAIL', '');
if (!defined('NOMINATIM_REFERER')) define('NOMINATIM_REFERER', '');

// Decision Support System (DSS) Multi-Criteria Weights & Bayesian Parameters
if (!defined('DSS_WEIGHT_RATING'))       define('DSS_WEIGHT_RATING', 0.40);
if (!defined('DSS_WEIGHT_PROXIMITY'))    define('DSS_WEIGHT_PROXIMITY', 0.40);
if (!defined('DSS_WEIGHT_AVAILABILITY')) define('DSS_WEIGHT_AVAILABILITY', 0.20);
if (!defined('DSS_BAYESIAN_M'))          define('DSS_BAYESIAN_M', 3);
if (!defined('DSS_BAYESIAN_PRIOR'))      define('DSS_BAYESIAN_PRIOR', 3.5);

function getBacolodBoundaryPolygon(): array {
    return [
        [10.7320, 122.9500], // Northwest coast (Bata boundary)
        [10.7300, 122.9900], // North (Talisay boundary / Matab-ang)
        [10.7180, 123.0300], // Northeast (Estefania / Talisay hills)
        [10.6900, 123.0750], // East (Alangilan foothills / Murcia border)
        [10.6400, 123.0800], // Southeast (Granada / Vista Alegre eastern hills)
        [10.6050, 123.0500], // Southeast (Mansilingan / Felisa / Murcia border)
        [10.5800, 123.0100], // South (Cabug / Handumanan / Bago City boundary)
        [10.5600, 122.9400], // South coast (Sum-ag / Pahanocoy / Bago boundary)
        [10.5750, 122.9050], // Southwest coast (Punta Taytay shoreline)
        [10.6250, 122.9220], // West coast (Tangub / Singcang / Reclamation)
        [10.6800, 122.9380], // Northwest coast (Downtown port / Banago shoreline)
        [10.7320, 122.9500], // Close boundary polygon
    ];
}

function isWithinBacolodBoundary(float $lat, float $lng): bool {
    if ($lat == 0.0 && $lng == 0.0) return false;
    $polygon = getBacolodBoundaryPolygon();
    $inside = false;
    $count = count($polygon);
    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
        $xi = $polygon[$i][1]; $yi = $polygon[$i][0];
        $xj = $polygon[$j][1]; $yj = $polygon[$j][0];
        $intersect = (($yi > $lat) !== ($yj > $lat))
            && ($lng < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi);
        if ($intersect) $inside = !$inside;
    }
    return $inside;
}

function getBacolodBarangayCoordinates(): array {
    return [
        'Alangilan'        => [10.6680, 123.0650],
        'Alijis'            => [10.6270, 122.9680],
        'Banago'           => [10.6960, 122.9450],
        'Bata'             => [10.7100, 122.9640],
        'Cabug'            => [10.5950, 122.9600],
        'Estefania'        => [10.6850, 122.9980],
        'Felisa'           => [10.6100, 122.9800],
        'Granada'          => [10.6720, 123.0300],
        'Handumanan'       => [10.6150, 123.0100],
        'Mandalagan'       => [10.6980, 122.9650],
        'Mansilingan'      => [10.6400, 123.0000],
        'Montevista'       => [10.6810, 122.9750],
        'Pahanocoy'        => [10.6080, 122.9380],
        'Punta Taytay'     => [10.5970, 122.9150],
        'Singcang-Airport' => [10.6410, 122.9420],
        'Sum-ag'           => [10.5960, 122.9370],
        'Taculing'         => [10.6550, 122.9600],
        'Tangub'           => [10.6200, 122.9400],
        'Villamonte'       => [10.6720, 122.9700],
        'Vista Alegre'     => [10.6550, 123.0100],
        'Barangay 1' => [10.6800, 122.9480],
        'Barangay 2' => [10.6780, 122.9490],
        'Barangay 3' => [10.6770, 122.9470],
        'Barangay 4' => [10.6760, 122.9460],
        'Barangay 5' => [10.6750, 122.9480],
        'Barangay 6' => [10.6740, 122.9490],
        'Barangay 7' => [10.6730, 122.9510],
        'Barangay 8' => [10.6720, 122.9480],
        'Barangay 9' => [10.6710, 122.9500],
        'Barangay 10' => [10.6700, 122.9520],
        'Barangay 11' => [10.6690, 122.9510],
        'Barangay 12' => [10.6680, 122.9490],
        'Barangay 13' => [10.6670, 122.9500],
        'Barangay 14' => [10.6660, 122.9520],
        'Barangay 15' => [10.6650, 122.9510],
        'Barangay 16' => [10.6640, 122.9530],
        'Barangay 17' => [10.6630, 122.9500],
        'Barangay 18' => [10.6620, 122.9520],
        'Barangay 19' => [10.6610, 122.9510],
        'Barangay 20' => [10.6600, 122.9530],
        'Barangay 21' => [10.6680, 122.9540],
        'Barangay 22' => [10.6690, 122.9560],
        'Barangay 23' => [10.6700, 122.9550],
        'Barangay 24' => [10.6710, 122.9570],
        'Barangay 25' => [10.6720, 122.9560],
        'Barangay 26' => [10.6730, 122.9580],
        'Barangay 27' => [10.6740, 122.9570],
        'Barangay 28' => [10.6750, 122.9590],
        'Barangay 29' => [10.6760, 122.9580],
        'Barangay 30' => [10.6770, 122.9600],
        'Barangay 31' => [10.6780, 122.9590],
        'Barangay 32' => [10.6790, 122.9610],
        'Barangay 33' => [10.6800, 122.9600],
        'Barangay 34' => [10.6810, 122.9620],
        'Barangay 35' => [10.6820, 122.9610],
        'Barangay 36' => [10.6830, 122.9630],
        'Barangay 37' => [10.6840, 122.9620],
        'Barangay 38' => [10.6850, 122.9640],
        'Barangay 39' => [10.6860, 122.9630],
        'Barangay 40' => [10.6870, 122.9650],
        'Barangay 41' => [10.6880, 122.9640],
    ];
}

// Geofencing — ONE shared geofence constant for arrival and complaint evidence (100 meters)
define('SHARED_GEOFENCE_RADIUS_METERS', 100.0);
define('ARRIVAL_RADIUS_KM', SHARED_GEOFENCE_RADIUS_METERS / 1000.0); // 0.10 km (100 meters)
define('MAX_ARRIVAL_ACCURACY_METERS', 50.0); // Reject arrival fixes with accuracy over 50 meters
define('LOCATION_POLL_INTERVAL', 10); // seconds

// Booking Timing & Billing Policies
define('MAX_BILLABLE_HOURS_PER_JOB', 8.0); // Capped at max 8 billable hours per job unless confirmed by admin
define('OVERTIME_REVIEW_THRESHOLD_HOURS', 12.0); // Jobs in progress > 12h require admin confirmation instead of auto-billing
define('CUSTOMER_DISPUTE_RESTRICTION_DAYS', 30); // 30-day booking restriction upon 3 upheld complaints

// Scheduling & Availability Policies
if (!defined('BOOKING_ESTIMATED_DURATION_MINUTES')) define('BOOKING_ESTIMATED_DURATION_MINUTES', 120); // 2 hours
if (!defined('BOOKING_TRAVEL_BUFFER_MINUTES'))       define('BOOKING_TRAVEL_BUFFER_MINUTES', 0);        // Configured travel buffer
if (!defined('BOOKING_MAX_HORIZON_DAYS'))            define('BOOKING_MAX_HORIZON_DAYS', 30);            // 30 calendar days
if (!defined('BOOKING_MIN_LEAD_HOURS'))              define('BOOKING_MIN_LEAD_HOURS', 1);               // 1 hour lead time for same-day
if (!defined('BOOKING_REQUEST_EXPIRY_HOURS'))        define('BOOKING_REQUEST_EXPIRY_HOURS', 24);        // Pending request expiry
if (!defined('BOOKING_PROPOSAL_EXPIRY_HOURS'))       define('BOOKING_PROPOSAL_EXPIRY_HOURS', 24);       // Proposal expiry

// Pagination
define('ITEMS_PER_PAGE', 15);

// Pricing policy
define('NONVERIFIED_MAX_HOURLY_RATE', 1000.00);

// Login security
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOGIN_LOCKOUT_MINUTES', 10);

// Email configuration (SMTP)
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_FROM_NAME', SITE_NAME);
if (!defined('DEMO_OTP_OVERRIDE_EMAIL')) define('DEMO_OTP_OVERRIDE_EMAIL', '');

// Roles
define('ROLE_CUSTOMER', 'customer');
define('ROLE_WORKER',   'worker');
define('ROLE_ADMIN',    'admin');

// Google OAuth callback is derived only from the canonical configured origin.
$googleCallback = null;
try {
    $canonicalGoogleCallback = buildTrustedAppUrl(
        defined('APP_URL') ? APP_URL : '',
        BASE_URL,
        APP_ENV,
        'google_login.php'
    );
    if (defined('GOOGLE_REDIRECT_URI') && GOOGLE_REDIRECT_URI !== $canonicalGoogleCallback) {
        throw new InvalidArgumentException('Configured Google callback does not match the canonical application URL.');
    }
    $googleCallback = defined('GOOGLE_REDIRECT_URI') ? GOOGLE_REDIRECT_URI : $canonicalGoogleCallback;
} catch (Throwable $e) {
    error_log('Google OAuth disabled: canonical callback URL configuration is missing or invalid.');
}
define('GOOGLE_OAUTH_ENABLED', $googleCallback !== null
    && defined('GOOGLE_CLIENT_ID')
    && GOOGLE_CLIENT_ID !== ''
    && GOOGLE_CLIENT_ID !== 'YOUR_GOOGLE_CLIENT_ID.apps.googleusercontent.com'
    && defined('GOOGLE_CLIENT_SECRET')
    && GOOGLE_CLIENT_SECRET !== ''
    && GOOGLE_CLIENT_SECRET !== 'YOUR_GOOGLE_CLIENT_SECRET');
if ($googleCallback !== null && !defined('GOOGLE_REDIRECT_URI')) {
    define('GOOGLE_REDIRECT_URI', $googleCallback);
}

$requiredSecrets = [
    'SMTP_USERNAME',
    'SMTP_APP_PASSWORD',
];

foreach ($requiredSecrets as $secret) {
    if (!defined($secret)) {
        http_response_code(500);
        die("<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Config Error</title></head>
             <body style='font-family:sans-serif;padding:2rem;'>
             <h2 style='color:#ef4444;'>Configuration Error</h2>
             <p>The required secret <strong>$secret</strong> is not defined.</p>
             <p>Please create <code>includes/config.local.php</code> and define the missing credentials.</p>
             </body></html>");
    }
}
