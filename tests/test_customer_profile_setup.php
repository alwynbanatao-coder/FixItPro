<?php
require_once __DIR__ . '/../includes/customer_profile.php';
require_once __DIR__ . '/../includes/customer_declarations.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$address = [
    'name' => 'Synthetic Customer',
    'email' => 'customer@example.test',
    'phone' => '09123456789',
    'address' => 'Near a public landmark; no house number',
    'default_barangay' => 'Villamonte',
    'default_landmark' => '',
    'default_lat' => '10.6680',
    'default_lng' => '122.9980',
    'address_confirmed' => '1',
];

$assert(customerProfileAddressInputError($address) === null, 'A valid Bacolod address without a house number is accepted.');
$assert(customerProfileAddressIsComplete($address), 'A profile with contact information, barangay and in-boundary pin is complete.');
$assert(customerAddressPinAssessment(['lat'=>10.668, 'lon'=>122.998, 'addresstype'=>'house', 'address'=>['house_number'=>'12']], 10.668, 122.998)['status'] === 'matched', 'Precise pin within 50 meters matches.');
$assert(customerAddressPinAssessment(['lat'=>10.6684, 'lon'=>122.998, 'addresstype'=>'house', 'address'=>['house_number'=>'12']], 10.668, 122.998)['status'] === 'matched', 'A roughly 44-meter precise offset matches.');
$assert(customerAddressPinAssessment(['lat'=>10.6685, 'lon'=>122.998, 'addresstype'=>'house', 'address'=>['house_number'=>'12']], 10.668, 122.998)['status'] === 'mismatch', 'A roughly 56-meter precise offset exceeds tolerance.');
$assert(customerAddressPinAssessment(['lat'=>10.669, 'lon'=>122.998, 'addresstype'=>'house', 'address'=>['house_number'=>'12']], 10.668, 122.998)['status'] === 'mismatch', 'Precise pin farther than 50 meters mismatches.');
$assert(customerAddressPinAssessment(['lat'=>10.669, 'lon'=>122.998, 'addresstype'=>'road', 'address'=>[]], 10.668, 122.998)['status'] === 'approximate', 'Approximate result does not reject the pin.');
$preciseResult = ['lat'=>10.668, 'lon'=>122.998, 'addresstype'=>'house', 'address'=>['house_number'=>'12', 'road'=>'Lacson Street']];
$assert(customerAddressPinAssessment($preciseResult, 10.668, 122.998, 'Unit 12', 'Lacson Street')['status'] === 'matched', 'Precise result agrees with the entered unit and street.');
$assert(customerAddressPinAssessment($preciseResult, 10.668, 122.998, 'Unit 14', 'Lacson Street')['status'] === 'approximate', 'A different house number is not labelled verified.');
$assert(customerAddressPinAssessment($preciseResult, 10.668, 122.998, 'Unit 12', 'Another Street')['status'] === 'approximate', 'A different street is not labelled verified.');
$assert(customerAddressPinAssessment(null, 10.668, 122.998)['status'] === 'unavailable', 'Unavailable lookup remains unverified.');
$assert(customerProfileAddressParts(['address'=>'Lacson Street','default_landmark'=>'unit:Block 2 Lot 5'])['house'] === 'Block 2 Lot 5', 'New optional house value is recovered.');
$assert(customerProfileAddressParts(['address'=>'Lacson Street','default_landmark'=>'Near the park'])['house'] === '', 'Legacy landmark is not misread as a house value.');

$invalidBarangay = $address;
$invalidBarangay['default_barangay'] = 'Outside Bacolod';
$assert(customerProfileAddressInputError($invalidBarangay) !== null, 'An unrecognized barangay is rejected.');
$assert(!customerProfileAddressIsComplete($invalidBarangay), 'An unrecognized barangay does not complete a profile.');

$missingPin = $address;
$missingPin['default_lat'] = '';
$missingPin['default_lng'] = '';
$assert(customerProfileAddressInputError($missingPin) !== null, 'A missing map pin is rejected.');
$assert(!customerProfileAddressIsComplete($missingPin), 'A missing map pin does not complete a profile.');

$outsidePin = $address;
$outsidePin['default_lat'] = '0';
$outsidePin['default_lng'] = '0';
$assert(customerProfileAddressInputError($outsidePin) !== null, 'An out-of-boundary map pin is rejected.');
$assert(!customerProfileAddressIsComplete($outsidePin), 'An out-of-boundary map pin does not complete a profile.');

$unmigrated = new PDO('sqlite::memory:');
$unmigrated->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$assert(!customerProfileAddressSchemaReady($unmigrated), 'Missing address columns report profile storage as unavailable.');
try {
    assertCustomerProfileAddressComplete($unmigrated, 1);
    $assert(false, 'Missing address schema must deny booking setup validation.');
} catch (DomainException $error) {
    $assert($error->getCode() === 503, 'Missing address schema fails closed with a setup/migration error.');
}
$assert(!customerDeclarationsReady($unmigrated), 'Missing declarations table reports declaration storage as unavailable.');
try {
    assertCustomerDeclarations($unmigrated, 1);
    $assert(false, 'Missing declarations table must deny booking creation.');
} catch (DomainException $error) {
    $assert($error->getCode() === 503, 'Missing declarations table fails closed with a setup/migration error.');
}
$declarationDb = new PDO('sqlite::memory:');
$declarationDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$declarationDb->exec('CREATE TABLE customer_declarations (user_id INTEGER PRIMARY KEY, policy_version TEXT NOT NULL, declared_at TEXT NOT NULL)');
$declarationDb->exec("INSERT INTO customer_declarations(user_id,policy_version,declared_at) VALUES (7,'20261125','2026-12-08 07:00:00')");
$recordedDeclarations = loadCustomerDeclarations($declarationDb, 7);
$assert(customerDeclarationsReady($declarationDb), 'Recorded customer declarations are readable from the configured table.');
$assert(($recordedDeclarations['policy_version'] ?? null) === '20261125' && ($recordedDeclarations['declared_at'] ?? null) === '2026-12-08 07:00:00', 'Customer declaration state includes its policy version and recorded timestamp.');
$assert(loadCustomerDeclarations($declarationDb, 8) === null, 'A customer without a declaration remains unrecorded.');
assertCustomerDeclarations($declarationDb, 7);

$malformed = $address;
$malformed['default_lat'] = ['10.6680'];
$assert(customerProfileAddressInputError($malformed) !== null, 'Array-shaped address input is rejected safely.');

$unconfirmed = $address;
$unconfirmed['address_confirmed'] = '';
$assert(customerProfileAddressInputError($unconfirmed) !== null, 'Customer confirmation is required.');

echo "PASS: {$checks} customer profile setup assertions.\n";
