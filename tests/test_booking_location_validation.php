<?php
// Database-free execution of the actual creation validation blocks. No bootstrap,
// authentication fixtures, SQL operations, uploads, or connection fallback.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/classes/BookingService.php';
$root = dirname(__DIR__);
$controller = file_get_contents($root.'/customer/includes/book_helpers.php');
$start = strpos($controller, '        $submittedIdempotencyToken = trim');
$end = strpos($controller, '            $bookingService = new BookingService', $start);
if ($start === false || $end === false) throw new RuntimeException('Controller boundaries changed.');
$controllerValidation = substr($controller, $start, $end-$start).'$passed = true; }';
$service = file_get_contents($root.'/includes/classes/BookingService.php');
$start = strpos($service, '        $description = trim($description);');
$end = strpos($service, '        // Verify Worker', $start);
if ($start === false || $end === false) throw new RuntimeException('Service boundaries changed.');
$serviceValidation = substr($service, $start, $end-$start);
$reflection = new ReflectionClass(BookingService::class);
$instance = $reflection->newInstanceWithoutConstructor();
$role = $reflection->getProperty('role'); $role->setAccessible(true); $role->setValue($instance, 'customer');
$count = 0;
$assert = static function ($ok, $label) use (&$count) { if (!$ok) throw new RuntimeException('FAIL: '.$label); ++$count; };
$description = 'Inspect the leaking kitchen pipe and repair all damaged connections then check for leaks before leaving today';
$base = ['worker_id'=>'1','category_id'=>'1','scheduled_at'=>'2030-01-10 10:00:00',
    'description'=>$description,'street'=>'123 Lacson Street','barangay'=>'Villamonte',
    'zone'=>'Near City Hall','lat'=>'10.668','lng'=>'122.998','destination_confirmed'=>'1'];
$runController = static function(array $input) use ($controllerValidation): array {
    $_POST = $input; $_FILES = []; $bacolod_barangays = customerProfileBarangays();
    $error = ''; $passed = false; eval($controllerValidation); return [$passed,$error];
};
$runService = Closure::bind(function ($input) use ($serviceValidation) {
    $description = $input['description'];
    $address = $input['street'].', '.$input['zone'].', '.$input['barangay'].', Bacolod City';
    $scheduledAt = $input['scheduled_at'];
    $lat = $input['lat'] === '' ? null : (float)$input['lat'];
    $lng = $input['lng'] === '' ? null : (float)$input['lng'];
    $destinationConfirmed = ($input['destination_confirmed'] ?? '') === '1';
    eval($serviceValidation); return true;
}, $instance, BookingService::class);
$assert($runController($base)[0], 'ordinary valid controller input accepted');
$assert($runService($base), 'ordinary valid service input accepted');
foreach (['Synthetic ', 'Offer ', ''] as $prefix) {
    foreach (['missing','outside','unconfirmed','partial'] as $case) {
        $input = $base; $input['description'] = $prefix.$description; $input['street'] = $prefix.$input['street'];
        if ($case === 'missing') $input['lat'] = $input['lng'] = '';
        if ($case === 'outside') $input['lat'] = $input['lng'] = '0';
        if ($case === 'unconfirmed') unset($input['destination_confirmed']);
        if ($case === 'partial') $input['lng'] = '';
        $assert(!$runController($input)[0], 'controller rejects '.$prefix.$case);
        $rejected = false;
        try {$runService($input);} catch (InvalidArgumentException $e) {$rejected = true;}
        $assert($rejected, 'service rejects '.$prefix.$case);
    }
}
foreach (['Infinity', '10.668junk', 'NaN'] as $bad) {
    $input = $base; $input['lat'] = $bad;
    $assert(!$runController($input)[0], 'controller rejects malformed coordinate');
}
echo "PASS: {$count} actual booking controller/service validation assertions (no database).\n";
