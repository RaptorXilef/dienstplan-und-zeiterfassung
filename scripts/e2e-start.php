<?php

declare(strict_types=1);

set_time_limit(0);

$projectRoot = dirname(__DIR__);
chdir($projectRoot);

/**
 * Resolves `-d extension=...` arguments for required extensions that are present
 * in `extension_dir` but not pre-enabled in the local CLI php.ini (e.g. XAMPP on Windows).
 *
 * @param list<string> $requiredExtensions
 *
 * @return list<string>
 */
$resolveExtensionArgs = static function (array $requiredExtensions): array {
    $args = [];
    $extensionDir = ini_get('extension_dir');
    if (!is_string($extensionDir) || $extensionDir === '') {
        return $args;
    }

    $normalizedExtensionDir = rtrim($extensionDir, '/\\');
    foreach ($requiredExtensions as $extension) {
        if (extension_loaded($extension)) {
            continue;
        }

        $candidateFiles = PHP_OS_FAMILY === 'Windows'
            ? ['php_'.$extension.'.dll', $extension.'.dll']
            : [$extension.'.so'];

        foreach ($candidateFiles as $file) {
            if (is_file($normalizedExtensionDir.DIRECTORY_SEPARATOR.$file)) {
                $args[] = '-d';
                $args[] = 'extension='.$extension;
                break;
            }
        }
    }

    return $args;
};

$extArgs = $resolveExtensionArgs(['pdo_sqlite', 'sqlite3', 'intl', 'mbstring', 'openssl', 'gd', 'zip', 'fileinfo']);

$perfArgs = [];
if (extension_loaded('xdebug')) {
    $perfArgs[] = '-d';
    $perfArgs[] = 'xdebug.mode=off';
}
if (extension_loaded('Zend OPcache')) {
    $perfArgs[] = '-d';
    $perfArgs[] = 'opcache.enable_cli=1';
}

$dbPath = $projectRoot.'/var/e2e/e2e.sqlite';
$normalizedDbPath = str_replace('\\', '/', $dbPath);
$databaseUrl = str_starts_with($normalizedDbPath, '/')
    ? 'sqlite:///'.$normalizedDbPath
    : 'sqlite:///'.ltrim($normalizedDbPath, '/');

$baseEnv = getenv();
$e2eEnv = array_merge(is_array($baseEnv) ? $baseEnv : [], [
    'APP_ENV' => 'test',
    'APP_DEBUG' => '0',
    'XDEBUG_MODE' => 'off',
    'DATABASE_URL' => $databaseUrl,
    'DOCTRINE_TEST_DBNAME_SUFFIX' => '',
]);

// 1. Seed isolated E2E SQLite database and verify public/build/.vite/manifest.json
$bootstrapCmd = array_merge([PHP_BINARY], $perfArgs, $extArgs, [$projectRoot.'/scripts/e2e-bootstrap.php']);
$bootstrapProc = proc_open($bootstrapCmd, [STDIN, STDOUT, STDERR], $bootstrapPipes, $projectRoot, $e2eEnv);
if (!is_resource($bootstrapProc)) {
    fwrite(STDERR, "[E2E ERROR] Konnte scripts/e2e-bootstrap.php nicht starten.\n");
    exit(1);
}

$bootstrapExit = proc_close($bootstrapProc);
if ($bootstrapExit !== 0) {
    exit($bootstrapExit);
}

// 2. Start isolated PHP built-in server on 127.0.0.1:8089 with custom router
$serverCmd = array_merge(
    [PHP_BINARY, '-d', 'variables_order=EGPCS'],
    $perfArgs,
    $extArgs,
    [
        '-S',
        '127.0.0.1:8089',
        '-t',
        $projectRoot.'/public',
        $projectRoot.'/scripts/e2e-router.php',
    ],
);

$serverProc = proc_open($serverCmd, [STDIN, STDOUT, STDERR], $serverPipes, $projectRoot, $e2eEnv);
if (!is_resource($serverProc)) {
    fwrite(STDERR, "[E2E ERROR] Konnte PHP-Server auf 127.0.0.1:8089 nicht starten.\n");
    exit(1);
}

exit(proc_close($serverProc));
