<?php
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/BookingStateMachine.php';
if (!defined('BASE_URL')) define('BASE_URL', 'https://fixitpro.test');
require_once __DIR__ . '/../includes/notification_workflows.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
    echo "PASS: $message\n";
};

$now = strtotime('2026-04-06 10:00:00 Asia/Manila');
$urgentSameDay = [
    'created_at' => '2026-04-06 09:00:00',
    'scheduled_at' => '2026-04-06 10:30:00',
];
$urgentDeadline = AppointmentValidator::pendingSlaDeadline($urgentSameDay);
$check($urgentDeadline === strtotime('2026-04-06 09:30:00 Asia/Manila'), 'urgent request within two hours gets a 30-minute window');
$check(AppointmentValidator::pendingRequestDeadline($urgentSameDay) === $urgentDeadline, 'worker response checks share the automated SLA deadline');
$check(!AppointmentValidator::isPendingSlaExpired($urgentSameDay, strtotime('2026-04-06 09:29:00 Asia/Manila')), 'urgent request remains pending before its deadline');
$check(AppointmentValidator::isPendingSlaExpired($urgentSameDay, strtotime('2026-04-06 09:30:00 Asia/Manila')), 'urgent request expires at its deadline');

$sameDay = [
    'created_at' => '2026-04-06 09:00:00',
    'scheduled_at' => '2026-04-06 15:00:00',
];
$check(
    AppointmentValidator::pendingSlaDeadline($sameDay) === strtotime('2026-04-06 11:00:00 Asia/Manila'),
    'same-day request scheduled more than two hours ahead gets a two-hour window'
);
$sameDayNearAppointment = [
    'created_at' => '2026-04-06 09:00:00',
    'scheduled_at' => '2026-04-06 11:30:00',
];
$check(
    AppointmentValidator::pendingSlaDeadline($sameDayNearAppointment) === strtotime('2026-04-06 10:30:00 Asia/Manila'),
    'same-day request expires at least one hour before its appointment'
);

$advanceByAge = [
    'created_at' => '2026-04-06 08:00:00',
    'scheduled_at' => '2026-04-08 15:00:00',
];
$check(
    AppointmentValidator::pendingSlaDeadline($advanceByAge) === strtotime('2026-04-06 20:00:00 Asia/Manila'),
    'advance request expires after 12 unanswered hours'
);

$urgentCappedAtAppointment = [
    'created_at' => '2026-04-06 09:00:00',
    'scheduled_at' => '2026-04-06 09:20:00',
];
$check(
    AppointmentValidator::pendingSlaDeadline($urgentCappedAtAppointment) === strtotime('2026-04-06 09:20:00 Asia/Manila'),
    'urgent response window is capped at its scheduled time'
);

$capped = $urgentSameDay + ['pending_expires_at' => '2026-04-06 09:10:00'];
$check(
    AppointmentValidator::pendingSlaDeadline($capped) === strtotime('2026-04-06 09:10:00 Asia/Manila'),
    'stored expiry can shorten but never extend the SLA'
);
$extended = $urgentSameDay + ['pending_expires_at' => '2026-04-06 09:45:00'];
$check(
    AppointmentValidator::pendingSlaDeadline($extended) === $urgentDeadline,
    'stored expiry cannot extend the SLA deadline'
);
$invalid = ['created_at' => 'not-a-date', 'scheduled_at' => '2026-04-06 15:00:00'];
$check(!AppointmentValidator::isPendingSlaExpired($invalid, $now), 'invalid timestamps fail closed without automatic expiry');

$check(BookingStateMachine::canTransition('pending', 'cancelled'), 'pending expiry uses the existing cancellation state');
$check(BookingStateMachine::canTransition('pending', 'expired'), 'pending expiry can use the explicit expired state');
$check(BookingStateMachine::allows('expire_pending', 'pending', 'system'), 'only the system may use the expiry action');
$check(!BookingStateMachine::allows('expire_pending', 'pending', 'customer'), 'customers cannot invoke the system expiry action');
$check(!BookingStateMachine::allows('expire_pending', 'pending', 'worker'), 'workers cannot invoke the system expiry action');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$check(BookingStateMachine::expiryStatus($pdo) === 'expired', 'SQLite expiry supports the explicit expired state');
$pdo->exec('CREATE TABLE bookings (id INTEGER PRIMARY KEY, customer_id INTEGER, worker_id INTEGER, booking_model TEXT, category_id INTEGER)');
$pdo->exec('CREATE TABLE booking_requested_services (booking_id INTEGER, service_id INTEGER, progress_status TEXT)');
$pdo->exec('CREATE TABLE service_catalog (id INTEGER PRIMARY KEY, category_id INTEGER)');
$pdo->exec("INSERT INTO bookings VALUES (41,5,9,'legacy_hourly',3),(42,5,9,'specific_quote',NULL)");
$pdo->exec("INSERT INTO booking_requested_services VALUES (42,101,'requested'),(42,102,'requested')");
$pdo->exec('INSERT INTO service_catalog VALUES (101,7),(102,7)');
$legacyUrl = notificationDestination(['dedupe_key' => 'booking-sla:41:customer', 'type' => 'booking'], 'customer', $pdo, 5);
$legacyQuery = [];
parse_str((string)parse_url($legacyUrl, PHP_URL_QUERY), $legacyQuery);
$check(
    str_contains($legacyUrl, '/customer/book.php?') && ($legacyQuery['category'] ?? null) === '3',
    'legacy rebooking notice opens the category-prefilled booking route'
);
$specificUrl = notificationDestination(['dedupe_key' => 'booking-sla:42:customer', 'type' => 'booking'], 'customer', $pdo, 5);
$specificQuery = [];
parse_str((string)parse_url($specificUrl, PHP_URL_QUERY), $specificQuery);
$check(
    str_contains($specificUrl, '/customer/book.php?')
        && ($specificQuery['services'] ?? null) === '101,102'
        && ($specificQuery['category'] ?? null) === '7',
    'specific-service rebooking notice restores the exact service scope'
);
$unauthorizedUrl = notificationDestination(['dedupe_key' => 'booking-sla:42:customer', 'type' => 'booking'], 'customer', $pdo, 99);
$check(str_contains($unauthorizedUrl, '/customer/history.php'), 'rebooking notification does not expose another customer booking');

echo "All $checks booking SLA policy checks passed.\n";
