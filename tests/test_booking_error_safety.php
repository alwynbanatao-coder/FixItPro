<?php
// No application bootstrap, sessions, database, upload, or real error-log writes.
require_once dirname(__DIR__) . '/includes/booking_errors.php';
$checks = 0;
function safetyCheck(bool $ok, string $label): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
}
$approved = [
    'Please provide a complete service address.',
    'The selected worker is not verified or cannot accept bookings.',
    'Estimated duration must be a whole number between 1 and 8.',
    'File size must not exceed 5MB.',
    'This booking request has expired and can no longer be accepted.',
    'This booking has already been accepted.',
    'This is not your booking.',
    'Cannot start work before confirmed arrival. Refresh the booking.',
    'A photo of the completed work is required to mark this job as done. Please upload a proof image.',
    'Bookings can only be scheduled up to 30 days in advance.',
    'Appointments must be scheduled at least 1 hour(s) in advance.',
    'Appointments must begin at standard start times: 08:00, 10:00, 13:00, 15:00, 17:00.',
    'Appointment interval (15:00 - 18:00) falls outside the worker’s working hours (08:00 - 17:00).',
    'Travel will be available on your scheduled work date. Scheduled: Nov 05, 2026 (Asia/Manila).',
    'Your booking privileges are temporarily suspended until November 5, 2026, 1:30 PM due to upheld disputes against your account. Please contact customer support if you believe this is in error.',
    'Cannot accept booking: Worker has a conflicting appointment or buffer interval booked at this time.',
    'Cannot propose this time: Worker marked this date unavailable.',
    'The proposed time slot is no longer available (Worker marked this date unavailable.). The existing booking has not been changed.',
];
foreach ($approved as $message) {
    foreach (['Exception','DomainException','InvalidArgumentException','RuntimeException'] as $type) {
        $logs = [];
        $result = bookingErrorResponse(new $type($message), 'create', function ($record) use (&$logs) { $logs[] = $record; });
        safetyCheck($result === ['expected'=>true,'message'=>$message], 'approved validation preserved');
        safetyCheck($logs === [], 'validation not logged as internal failure');
    }
}
$sentinel = 'SYNTHETIC_PRIVATE_MARKER';
$unexpected = [
    new PDOException('SQLSTATE[23000] INSERT INTO bookings VALUES (' . $sentinel . ')'),
    new PDOException($approved[0]),
    new PDOException('GPS write failed with synthetic coordinates 10.12345678, 122.87654321 ' . $sentinel),
    new RuntimeException('Permission denied C:/private/' . $sentinel . '.pdf'),
    new Exception('smtp_password=' . $sentinel),
    new DomainException('SQLSTATE[HY000] ' . $sentinel),
    new InvalidArgumentException('oauth_secret=' . $sentinel),
    new TypeError('Internal argument ' . $sentinel),
    new Error('Internal failure ' . $sentinel),
    new InvalidArgumentException($approved[0], 0, new PDOException($sentinel)),
    new Exception('Cannot accept booking: ' . $sentinel),
    new Exception('Bookings can only be scheduled up to 30 days in advance.' . "\n" . $sentinel),
    new Exception('The proposed time slot is no longer available (' . $sentinel . '). The existing booking has not been changed.'),
    new RuntimeException('Failed to create target upload directory.'),
];
foreach ($unexpected as $error) foreach (['create','action','dispatch_action','slots','location','dispatch_read','complaint','billing',$sentinel] as $context) {
    $logs = [];
    $result = bookingErrorResponse($error, $context, function ($record) use (&$logs) { $logs[] = $record; });
    safetyCheck($result['expected'] === false, 'unexpected error not approved');
    safetyCheck(!str_contains(json_encode([$result,$logs]), $sentinel), 'no synthetic private data in response or diagnostics');
    safetyCheck(count($logs) === 1, 'diagnostic emitted');
    $record = json_decode($logs[0], true, 512, JSON_THROW_ON_ERROR);
    safetyCheck(array_keys($record) === ['event','operation','kind','source','line'], 'metadata-only diagnostic');
    safetyCheck(!str_contains($logs[0], 'SQLSTATE') && !str_contains($logs[0], 'C:/private') && !str_contains($logs[0], '10.12345678'), 'no SQL or private path logged');
}
$safe = bookingErrorResponse(new RuntimeException($sentinel), 'create', static function () { throw new RuntimeException('synthetic logger failure'); });
safetyCheck(!$safe['expected'], 'logging failure does not escape');
$upload = bookingErrorResponse(new RuntimeException('Invalid file format (text/plain). Allowed formats: JPG/JPEG, PNG, WebP.'), 'create');
safetyCheck($upload['expected'] && $upload['message'] === 'Choose a JPG, PNG or WebP image for this booking.', 'safe upload guidance');
// Source integration check: all four immediate controller boundaries use policy.
foreach (['customer/includes/book_helpers.php','api/booking.php','api/job_action.php','api/worker_slots.php','api/geofence.php','api/worker_dispatch.php'] as $file) {
    $source = file_get_contents(dirname(__DIR__) . '/' . $file);
    safetyCheck(str_contains($source, 'bookingErrorResponse('), 'booking boundary integrated');
    safetyCheck(!str_contains($source, '->getMessage()'), 'raw exception output removed from boundary');
}
echo "PASS: {$checks} booking error safety checks; no database or real logs used.\n";
