<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__);

// Ensure isolated E2E environment variables are populated into $_SERVER and $_ENV
// even when php.ini sets variables_order=GPCS (e.g. XAMPP on Windows).
$dbPath = $projectRoot.'/var/e2e/e2e.sqlite';
$normalizedDbPath = str_replace('\\', '/', $dbPath);
$expectedDatabaseUrl = str_starts_with($normalizedDbPath, '/')
    ? 'sqlite:///'.$normalizedDbPath
    : 'sqlite:///'.ltrim($normalizedDbPath, '/');

$forcedEnv = [
    'APP_ENV' => 'test',
    'APP_DEBUG' => '0',
    'DATABASE_URL' => $expectedDatabaseUrl,
    'DOCTRINE_TEST_DBNAME_SUFFIX' => '',
];

foreach ($forcedEnv as $key => $value) {
    putenv($key.'='.$value);
    $_SERVER[$key] = $value;
    $_ENV[$key] = $value;
}

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url(is_string($requestUri) ? $requestUri : '/', PHP_URL_PATH);
$normalizedPath = is_string($path) && $path !== '' ? $path : '/';

$publicRoot = $projectRoot.'/public';
$candidate = $publicRoot.$normalizedPath;
$realPublicRoot = realpath($publicRoot);
$realCandidate = realpath($candidate);

if (
    $normalizedPath !== '/'
    && $realPublicRoot !== false
    && $realCandidate !== false
    && str_starts_with($realCandidate, $realPublicRoot)
    && is_file($realCandidate)
) {
    $extension = strtolower(pathinfo($realCandidate, PATHINFO_EXTENSION));
    $mimeMap = [
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'webmanifest' => 'application/manifest+json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
    ];

    if (isset($mimeMap[$extension])) {
        header('Content-Type: '.$mimeMap[$extension]);
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: '.(string) filesize($realCandidate));
        readfile($realCandidate);

        return true;
    }

    return false;
}

$_SERVER['SCRIPT_FILENAME'] = $publicRoot.'/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require $publicRoot.'/index.php';
