<?php
// Database-free unit tests for fake booking address prevention
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/service_area.php';
require_once __DIR__ . '/../includes/booking_errors.php';

$checks = 0;
function testCheck(bool $condition, string $msg): void {
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException("FAIL: " . $msg);
    }
}

// 1. validateBookingAddressQuality tests
testCheck(validateBookingAddressQuality('') !== null, 'empty street rejected');
testCheck(validateBookingAddressQuality('123') !== null, 'short street rejected');
testCheck(validateBookingAddressQuality('onewordonlystreet') !== null, 'single word rejected');
testCheck(validateBookingAddressQuality('aaaaaaa street') !== null, 'repeated char rejected');
testCheck(validateBookingAddressQuality('test') !== null, 'placeholder test rejected');
testCheck(validateBookingAddressQuality('asdf') !== null, 'placeholder asdf rejected');
testCheck(validateBookingAddressQuality('123 Lacson Street') === null, 'valid street accepted');
testCheck(validateBookingAddressQuality('Purok San Jose, Block 4') === null, 'valid purok accepted');

testCheck(validateBookingAddressQuality('123 Lacson Street', 'near') !== null, 'short landmark rejected');
testCheck(validateBookingAddressQuality('123 Lacson Street', 'none') !== null, 'placeholder landmark rejected');
testCheck(validateBookingAddressQuality('123 Lacson Street', 'Near Barangay Hall') === null, 'valid landmark accepted');

// 2. assertAddressBarangayPinConsistency tests
$bataCoords = getBacolodBarangayCoordinates()['Bata'];
assertAddressBarangayPinConsistency('Bata', $bataCoords[0], $bataCoords[1]);
testCheck(true, 'exact Bata centroid matches');

// Point within ~0.8 km of Bata
assertAddressBarangayPinConsistency('Bata', $bataCoords[0] + 0.005, $bataCoords[1] + 0.005);
testCheck(true, 'nearby point within Bata matches');

// Pin in Bata paired with distant Sum-ag
$caught = false;
try {
    assertAddressBarangayPinConsistency('Sum-ag', $bataCoords[0], $bataCoords[1]);
} catch (InvalidArgumentException $e) {
    $caught = true;
    testCheck(str_contains($e->getMessage(), 'away from Sum-ag\'s center'), 'distance error matches expected text');
}
testCheck($caught, 'inconsistent pin-barangay rejected');

// 3. Error safety approval
$approved = approvedBookingErrorMessage(new InvalidArgumentException("The pinned location is 12.5 km away from Sum-ag's center. Please place your pin within Sum-ag or select the matching barangay."));
testCheck($approved !== null, 'distance pattern approved');

$approved2 = approvedBookingErrorMessage(new InvalidArgumentException('A confirmed map pin within Bacolod City is required.'));
testCheck($approved2 !== null, 'pin required message approved');

echo "PASS: {$checks} address prevention tests passed!\n";

