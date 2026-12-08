<?php
require_once __DIR__ . '/../includes/service_area.php';
require_once __DIR__ . '/../includes/classes/PrivateReverseGeocoder.php';

function assertReverseGeocodeSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

function expectReverseGeocodeError(callable $callback, string $expectedCode): void
{
    try {
        $callback();
    } catch (PrivateReverseGeocoderException $exception) {
        assertReverseGeocodeSame($expectedCode, $exception->errorCode, 'Unexpected private geocoder error.');
        return;
    }
    throw new RuntimeException('Expected private geocoder error: ' . $expectedCode);
}

if (!function_exists('curl_init') || !function_exists('proc_open')) {
    throw new RuntimeException('This test requires PHP cURL and proc_open.');
}

$inside = [10.6765, 122.9509];
if (!isWithinBacolodBoundary($inside[0], $inside[1])) {
    throw new RuntimeException('The synthetic test coordinate must be inside the actual Bacolod boundary.');
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) {
    throw new RuntimeException('Could not allocate a loopback port for the mock geocoder.');
}
$socketAddress = stream_socket_get_name($socket, false);
fclose($socket);
if (!is_string($socketAddress) || !preg_match('/:(\d+)$/', $socketAddress, $matches)) {
    throw new RuntimeException('Could not determine the mock geocoder port.');
}

$port = (int)$matches[1];
$nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
$process = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/mock_private_reverse_geocoder_router.php'],
    [
        0 => ['pipe', 'r'],
        1 => ['file', $nullDevice, 'a'],
        2 => ['file', $nullDevice, 'a'],
    ],
    $pipes,
    __DIR__
);
if (!is_resource($process)) {
    throw new RuntimeException('Could not start the loopback mock geocoder.');
}
if (isset($pipes[0]) && is_resource($pipes[0])) {
    fclose($pipes[0]);
}

try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $connection = @fsockopen('127.0.0.1', $port, $connectError, $connectMessage, 0.1);
        if (is_resource($connection)) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    if (!$ready) {
        throw new RuntimeException('The loopback mock geocoder did not become ready.');
    }

    $baseUrl = 'http://127.0.0.1:' . $port;
    $full = (new PrivateReverseGeocoder($baseUrl . '/full'))->lookup($inside[0], $inside[1]);
    assertReverseGeocodeSame(true, $full['success'], 'Expected successful private lookup.');
    assertReverseGeocodeSame(true, $full['city_verified'], 'Expected the Bacolod boundary to be verified.');
    assertReverseGeocodeSame('12', $full['address']['house_number'], 'Expected returned house number.');
    assertReverseGeocodeSame('Purok 4', $full['address']['purok'], 'Expected returned purok.');
    if (isset($full['address']['unexpected'])) {
        throw new RuntimeException('The provider returned an unapproved address component.');
    }

    $missing = (new PrivateReverseGeocoder($baseUrl . '/missing'))->lookup($inside[0], $inside[1]);
    assertReverseGeocodeSame(['city' => 'Bacolod', 'country' => 'Philippines'], $missing['address'], 'Only available components should be returned.');

    expectReverseGeocodeError(
        static function () use ($baseUrl, $inside): void {
            (new PrivateReverseGeocoder($baseUrl . '/wrong-city'))->lookup($inside[0], $inside[1]);
        },
        'city_mismatch'
    );
    expectReverseGeocodeError(
        static function () use ($baseUrl, $inside): void {
            (new PrivateReverseGeocoder($baseUrl . '/bad-json'))->lookup($inside[0], $inside[1]);
        },
        'reverse_geocoder_failed'
    );
    expectReverseGeocodeError(
        static function () use ($baseUrl, $inside): void {
            (new PrivateReverseGeocoder($baseUrl . '/provider-error'))->lookup($inside[0], $inside[1]);
        },
        'reverse_geocoder_failed'
    );
    expectReverseGeocodeError(
        static function () use ($baseUrl, $inside): void {
            (new PrivateReverseGeocoder($baseUrl . '/redirect'))->lookup($inside[0], $inside[1]);
        },
        'reverse_geocoder_failed'
    );
    expectReverseGeocodeError(
        static function () use ($inside): void {
            (new PrivateReverseGeocoder(''))->lookup($inside[0], $inside[1]);
        },
        'reverse_geocoder_disabled'
    );
    expectReverseGeocodeError(
        static function () use ($inside): void {
            (new PrivateReverseGeocoder('https://8.8.8.8/reverse'))->lookup($inside[0], $inside[1]);
        },
        'reverse_geocoder_configuration_invalid'
    );
    expectReverseGeocodeError(
        static function () use ($baseUrl, $inside): void {
            (new PrivateReverseGeocoder($baseUrl . '/reverse?token=not-allowed'))->lookup($inside[0], $inside[1]);
        },
        'reverse_geocoder_configuration_invalid'
    );
    expectReverseGeocodeError(
        static function (): void {
            (new PrivateReverseGeocoder('http://127.0.0.1/reverse'))->lookup(10.9, 123.5);
        },
        'outside_service_area'
    );

    echo "Private profile reverse-geocoder tests passed.\n";
} finally {
    proc_terminate($process);
    proc_close($process);
}
