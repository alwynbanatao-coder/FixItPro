<?php

final class PrivateReverseGeocoderException extends RuntimeException
{
    public $errorCode;
    public $httpStatus;

    public function __construct(string $errorCode, int $httpStatus, string $message)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
    }
}

final class PrivateReverseGeocoder
{
    private const MAX_RESPONSE_BYTES = 1048576;
    private const ADDRESS_KEYS = [
        'house_number', 'house_name', 'unit', 'flat', 'block', 'lot',
        'road', 'pedestrian', 'street', 'footway', 'path', 'residential',
        'subdivision', 'purok', 'sitio', 'suburb', 'neighbourhood', 'quarter', 'hamlet',
        'locality', 'village', 'city_district', 'municipality', 'town', 'city', 'state_district',
        'state', 'postcode', 'country',
    ];

    private $endpoint;

    public function __construct(string $endpoint)
    {
        $this->endpoint = trim($endpoint);
    }

    public function lookup(float $lat, float $lng): array
    {
        if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            throw new PrivateReverseGeocoderException(
                'invalid_coordinates',
                422,
                'The selected map coordinates are invalid.'
            );
        }

        if (!function_exists('isWithinBacolodBoundary') || !isWithinBacolodBoundary($lat, $lng)) {
            throw new PrivateReverseGeocoderException(
                'outside_service_area',
                422,
                'The selected pin is outside Bacolod City.'
            );
        }

        if ($this->endpoint === '') {
            throw new PrivateReverseGeocoderException(
                'reverse_geocoder_disabled',
                503,
                'Private automatic address lookup is not configured. Enter the address manually.'
            );
        }

        [$url, $resolve] = $this->buildRequest($lat, $lng);
        $response = $this->fetch($url, $resolve);
        $data = json_decode($response, true);
        if (!is_array($data) || !is_array($data['address'] ?? null)) {
            throw $this->providerError();
        }

        $address = $data['address'];
        $providerCity = $this->firstProviderCity($address);
        if ($providerCity !== null && !$this->isBacolodCity($providerCity)) {
            throw new PrivateReverseGeocoderException(
                'city_mismatch',
                422,
                'The returned address does not match Bacolod City. Please review the selected pin.'
            );
        }

        return [
            'success' => true,
            'city' => 'Bacolod City',
            'city_verified' => true,
            'address' => $this->sanitizeAddress($address),
        ];
    }

    private function buildRequest(float $lat, float $lng): array
    {
        if (!filter_var($this->endpoint, FILTER_VALIDATE_URL)) {
            throw $this->configurationError();
        }

        $parts = parse_url($this->endpoint);
        if (!is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw $this->configurationError();
        }

        $host = strtolower(rtrim(trim((string)($parts['host'] ?? ''), '[]'), '.'));
        if ($host === '' || preg_match('/[\s\/?#@]/', $host)) {
            throw $this->configurationError();
        }

        $scheme = strtolower($parts['scheme']);
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) {
            throw $this->configurationError();
        }

        $isIpAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $addresses = $isIpAddress ? [$host] : $this->resolveHost($host);
        foreach ($addresses as $address) {
            if (!$this->isPrivateIpAddress($address)) {
                throw $this->configurationError();
            }
        }

        $path = (string)($parts['path'] ?? '/');
        $urlHost = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $host . ']' : $host;
        $authority = $urlHost . (isset($parts['port']) ? ':' . $port : '');
        $query = http_build_query([
            'format' => 'jsonv2',
            'addressdetails' => 1,
            'lat' => $lat,
            'lon' => $lng,
        ], '', '&', PHP_QUERY_RFC3986);

        $resolve = [];
        if (!$isIpAddress) {
            $resolvedForCurl = array_map(static function (string $address): string {
                return strpos($address, ':') !== false ? '[' . $address . ']' : $address;
            }, $addresses);
            $resolve[] = $host . ':' . $port . ':' . implode(',', $resolvedForCurl);
        }

        return [$scheme . '://' . $authority . $path . '?' . $query, $resolve];
    }

    private function resolveHost(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        if (is_array($records)) {
            foreach ($records as $record) {
                $address = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP)) {
                    $addresses[] = $address;
                }
            }
        }

        $addresses = array_values(array_unique($addresses));
        if (!$addresses) {
            throw $this->configurationError();
        }
        return $addresses;
    }

    private function isPrivateIpAddress(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $mappedIpv4 = inet_ntop(substr($packed, 12));
            return is_string($mappedIpv4) && $this->isPrivateIpAddress($mappedIpv4);
        }

        $ranges = strlen($packed) === 4
            ? ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '169.254.0.0/16']
            : ['::1/128', 'fc00::/7', 'fe80::/10'];
        foreach ($ranges as $range) {
            if ($this->ipMatchesCidr($packed, $range)) {
                return true;
            }
        }
        return false;
    }

    private function ipMatchesCidr(string $packedAddress, string $cidr): bool
    {
        [$network, $prefixText] = explode('/', $cidr, 2);
        $packedNetwork = inet_pton($network);
        if ($packedNetwork === false || strlen($packedNetwork) !== strlen($packedAddress)) {
            return false;
        }

        $prefix = (int)$prefixText;
        $wholeBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        if (substr($packedAddress, 0, $wholeBytes) !== substr($packedNetwork, 0, $wholeBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;
        return (ord($packedAddress[$wholeBytes]) & $mask) === (ord($packedNetwork[$wholeBytes]) & $mask);
    }

    private function fetch(string $url, array $resolve): string
    {
        if (!function_exists('curl_init')) {
            throw $this->providerError();
        }

        $handle = curl_init($url);
        if ($handle === false) {
            throw $this->providerError();
        }

        $body = '';
        $tooLarge = false;
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'FixItPro-PrivateReverseGeocoder/1.0',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($resolve) {
            $options[CURLOPT_RESOLVE] = $resolve;
        }
        if (!curl_setopt_array($handle, $options)) {
            curl_close($handle);
            throw $this->providerError();
        }

        $result = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($result === false || $tooLarge || $status < 200 || $status >= 300) {
            throw $this->providerError();
        }
        return $body;
    }

    private function firstProviderCity(array $address): ?string
    {
        foreach (['city', 'town', 'municipality'] as $key) {
            if (isset($address[$key]) && is_string($address[$key]) && trim($address[$key]) !== '') {
                return trim($address[$key]);
            }
        }
        return null;
    }

    private function isBacolodCity(string $city): bool
    {
        $normalized = strtolower((string)preg_replace('/[^a-z]/i', '', $city));
        return in_array($normalized, ['bacolod', 'bacolodcity'], true);
    }

    private function sanitizeAddress(array $address): array
    {
        $safe = [];
        foreach (self::ADDRESS_KEYS as $key) {
            $value = $address[$key] ?? null;
            if (!is_string($value) && !is_numeric($value)) {
                continue;
            }
            $value = trim((string)$value);
            $value = preg_replace('/[\x00-\x1F\x7F]/', ' ', $value);
            $value = trim((string)preg_replace('/\s+/', ' ', (string)$value));
            if ($value !== '') {
                $safe[$key] = function_exists('mb_substr')
                    ? mb_substr($value, 0, 256, 'UTF-8')
                    : substr($value, 0, 256);
            }
        }
        return $safe;
    }

    private function configurationError(): PrivateReverseGeocoderException
    {
        return new PrivateReverseGeocoderException(
            'reverse_geocoder_configuration_invalid',
            503,
            'The configured private address lookup is unavailable. Enter the address manually.'
        );
    }

    private function providerError(): PrivateReverseGeocoderException
    {
        return new PrivateReverseGeocoderException(
            'reverse_geocoder_failed',
            502,
            'Could not retrieve address details from the private lookup. Enter the address manually.'
        );
    }
}
