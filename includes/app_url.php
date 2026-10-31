<?php

function buildTrustedAppUrl(string $appUrl, string $baseUrl, string $environment, string $relativePath, array $query = []): string {
    $parts = parse_url($appUrl);
    if (
        $appUrl === '' ||
        trim($appUrl) !== $appUrl ||
        !is_array($parts) ||
        empty($parts['scheme']) ||
        empty($parts['host']) ||
        isset($parts['user']) ||
        isset($parts['pass']) ||
        isset($parts['query']) ||
        isset($parts['fragment']) ||
        (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
    ) {
        throw new InvalidArgumentException('APP_URL must be a valid origin without an application path.');
    }

    $scheme = strtolower($parts['scheme']);
    $host = strtolower(trim($parts['host'], '[]'));
    $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
    $validHost = $isIp
        || $host === 'localhost'
        || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;

    if (!$validHost) {
        throw new InvalidArgumentException('APP_URL contains an invalid host.');
    }

    if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
        throw new InvalidArgumentException('APP_URL contains an invalid port.');
    }

    $isLoopback = $host === 'localhost'
        || $host === '::1'
        || $host === '127.0.0.1';
    $isLocalHttp = $scheme === 'http' && $environment === 'development' && $isLoopback;
    if ($scheme !== 'https' && !$isLocalHttp) {
        throw new InvalidArgumentException('APP_URL must use HTTPS except for explicitly configured local development.');
    }

    if (
        ($baseUrl !== '' && $baseUrl[0] !== '/') ||
        str_contains($baseUrl, '\\') ||
        str_contains($baseUrl, '?') ||
        str_contains($baseUrl, '#') ||
        preg_match('~(?:^|/)\.{1,2}(?:/|$)~', rawurldecode($baseUrl))
    ) {
        throw new InvalidArgumentException('BASE_URL must be a safe application path.');
    }

    if (!preg_match('/\A[A-Za-z0-9_-]+\.php\z/', $relativePath)) {
        throw new InvalidArgumentException('The application URL path is invalid.');
    }

    $authority = $parts['host'];
    if (strpos($host, ':') !== false && $authority[0] !== '[') {
        $authority = '[' . $host . ']';
    }
    if (isset($parts['port'])) {
        $authority .= ':' . $parts['port'];
    }

    $applicationPath = trim($baseUrl, '/');
    $path = '/' . ($applicationPath === '' ? '' : $applicationPath . '/') . $relativePath;
    $queryString = $query === []
        ? ''
        : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

    return $scheme . '://' . $authority . $path . $queryString;
}
