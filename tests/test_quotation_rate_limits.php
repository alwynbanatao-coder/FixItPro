<?php
ini_set('session.save_path', sys_get_temp_dir());
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';
require_once __DIR__ . '/../includes/classes/BookingService.php';

$builder = (new ReflectionClass(QuotationRequestService::class))->newInstanceWithoutConstructor();
$line = new ReflectionMethod(QuotationRequestService::class, 'laborLine');
$line->setAccessible(true);
$service = [
    'service_id' => 1,
    'service_name_snapshot' => 'Synthetic measured service',
    'quantity' => '2.000',
    'quantity_unit' => 'Sqm',
    'reference_price_lower' => '100.00',
    'reference_price_upper' => '200.00',
];
$scope = 'Includes the full measured synthetic work scope';
$accept = static function (array $service, string $quantity, array $labor) use ($builder, $line): void {
    $line->invoke($builder, $service, (string)$service['quantity'], $quantity, $labor);
};
$reject = static function (array $service, string $quantity, array $labor) use ($accept): void {
    try { $accept($service, $quantity, $labor); }
    catch (DomainException $e) { return; }
    throw new RuntimeException('Out-of-range labor was accepted.');
};

$accept($service, '2.000', ['method'=>'unit_based','amount'=>'100.00']);
$accept($service, '2.000', ['method'=>'unit_based','amount'=>'200.00']);
$reject($service, '2.000', ['method'=>'unit_based','amount'=>'99.99']);
$reject($service, '2.000', ['method'=>'unit_based','amount'=>'200.01']);
$accept($service, '2.000', ['method'=>'fixed','amount'=>'200.00','scope_note'=>$scope]);
$accept($service, '2.000', ['method'=>'fixed','amount'=>'400.00','scope_note'=>$scope]);
$reject($service, '2.000', ['method'=>'fixed','amount'=>'199.99','scope_note'=>$scope]);
$reject($service, '2.000', ['method'=>'fixed','amount'=>'400.01','scope_note'=>$scope]);
$reject($service, '10.000', ['method'=>'fixed','amount'=>'400.00','scope_note'=>$scope]);
$reject($service, '10.000', ['method'=>'fixed','amount'=>'1000.00','scope_note'=>$scope]);
$corrected=$line->invoke($builder,$service,'2.000','10.000',['method'=>'fixed','amount'=>'1000.00','scope_note'=>$scope,'quantity_reason'=>'Measured area is larger than the estimate']);
if (!str_contains($corrected['service']['scope_note'],'Quantity correction: Measured area is larger than the estimate')) throw new RuntimeException('Customer-visible quantity reason was not saved.');
$job = array_replace($service, ['quantity_unit'=>'Job','quantity'=>'1.000']);
$accept($job, '1.000', ['amount'=>'100.00','scope_note'=>$scope]);
$reject($job, '1.000', ['amount'=>'200.01','scope_note'=>$scope]);
echo "PASS: unit, Pakyawan and Job quotation labor stay within the validated service range.\n";
