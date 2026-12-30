<?php

declare(strict_types=1);

/**
 * Isolierter E2E-Server-Starter fuer Playwright (`scripts/e2e-start.php`).
 *
 * - Fail-Fast-Pruefung auf Port 127.0.0.1:8089
 * - Deaktiviert Xdebug & PCOV und aktiviert OPcache im CLI-Modus
 * - Leert veralteten `var/cache/test/` (deaktivierbar per `E2E_SKIP_CACHE_CLEAR=1`)
 * - Fuehrt optional `scripts/e2e-bootstrap.php` aus
 * - Startet `php -S 127.0.0.1:8089` mit sauberem Ctrl+C-/SIGTERM-Shutdown und
 *   filtert Routine-Verbindungsrauschen (`Accepted`/`Closing`/`2xx`/`3xx`/`404`),
 *   waehrend echte Fehler & 5xx sofort auf STDERR durchgereicht werden
 *   (komplettes Log in `var/e2e/server-stderr.log`).
 */
set_time_limit(0);
ob_implicit_flush(true);

$projectRoot = dirname(__DIR__);
chdir($projectRoot);

$host = '127.0.0.1';
$port = 8089;

// 0. Fail-Fast: pruefen, ob der E2E-Port bereits durch einen alten Prozess belegt ist
$portProbe = @fsockopen($host, $port, $errno, $errstr, 0.3);
if (is_resource($portProbe)) {
    fclose($portProbe);
    fwrite(
        STDERR,
        sprintf("[E2E ERROR] Port %s:%d ist bereits belegt. Bitte laufenden PHP-Server beenden und erneut starten.\n", $host, $port),
    );
    exit(1);
}

/**
 * Ermittelt `-d extension=...`-Argumente fuer benoetigte Extensions, die im
 * `extension_dir` vorhanden, aber in der CLI-php.ini nicht voraktiviert sind.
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

/**
 * Liest neu angehaengte Bytes aus einer wachsenden Logdatei (deadlock-frei unter Windows).
 */
$readAppendedBytes = static function (string $filePath, int &$offset): string {
    clearstatcache(true, $filePath);
    $size = @filesize($filePath);
    if (!is_int($size) || $size <= $offset) {
        return '';
    }

    $fh = @fopen($filePath, 'rb');
    if (!is_resource($fh)) {
        return '';
    }

    try {
        if (@fseek($fh, $offset) !== 0) {
            return '';
        }
        $chunk = @fread($fh, $size - $offset);
        if (!is_string($chunk) || $chunk === '') {
            return '';
        }
        $offset += strlen($chunk);

        return $chunk;
    } finally {
        fclose($fh);
    }
};

/**
 * Erkennt Routine-Logzeilen des PHP-Built-in-Servers (`Accepted`/`Closing`/`2xx`/`3xx`/`404`).
 * Echte PHP-Fehler, Warnungen, Exceptions und 5xx-Statuszeilen bleiben immer sichtbar.
 */
$isRoutineServerNoise = static fn (string $line): bool => preg_match(
    '/^\[[^\]]+\]\s+(?:127\.0\.0\.1:\d+\s+(?:Accepted|Closing|\[(?:2\d\d|3\d\d|404)\]:)|PHP\s+\d+\.\d+\.\d+\s+Development Server\b)/',
    trim($line),
) === 1;

/**
 * Leitet nur relevante (nicht-Rausch-)Zeilen live an STDERR weiter.
 */
$flushErrorLines = static function (string &$buffer, bool $flushRemainder) use ($isRoutineServerNoise): void {
    while (($nlPos = strpos($buffer, "\n")) !== false) {
        $line = rtrim(substr($buffer, 0, $nlPos), "\r\n");
        $buffer = substr($buffer, $nlPos + 1);

        if (trim($line) === '' || $isRoutineServerNoise($line)) {
            continue;
        }
        fwrite(STDERR, $line."\n");
    }

    if ($flushRemainder && trim($buffer) !== '') {
        $line = trim($buffer);
        $buffer = '';
        if (!$isRoutineServerNoise($line)) {
            fwrite(STDERR, $line."\n");
        }
    }
};

$extArgs = $resolveExtensionArgs(['pdo_sqlite', 'sqlite3', 'intl', 'mbstring', 'openssl', 'gd', 'zip', 'fileinfo']);

$perfArgs = [];
if (extension_loaded('xdebug')) {
    $perfArgs[] = '-d';
    $perfArgs[] = 'xdebug.mode=off';
}
if (extension_loaded('pcov')) {
    $perfArgs[] = '-d';
    $perfArgs[] = 'pcov.enabled=0';
}
if (extension_loaded('Zend OPcache')) {
    $perfArgs[] = '-d';
    $perfArgs[] = 'opcache.enable_cli=1';
}

$e2eDir = $projectRoot.'/var/e2e';
if (!is_dir($e2eDir) && !@mkdir($e2eDir, 0775, true) && !is_dir($e2eDir)) {
    fwrite(STDERR, sprintf("[E2E ERROR] Konnte Verzeichnis %s nicht erstellen.\n", $e2eDir));
    exit(1);
}

$dbPath = $e2eDir.'/e2e.sqlite';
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
// Keine ParaTest-Worker-Isolation oder Farb-Konflikte in den E2E-Server vererben
unset($e2eEnv['TEST_TOKEN'], $e2eEnv['FORCE_COLOR']);

// 1. Veralteten `var/cache/test/` leeren (da APP_DEBUG=0 Templates/Routen sonst nicht neu kompiliert)
$skipCacheClear = getenv('E2E_SKIP_CACHE_CLEAR') === '1';
$consoleBin = $projectRoot.'/bin/console';
if (!$skipCacheClear && is_file($consoleBin)) {
    $cacheClearCmd = array_merge(
        [PHP_BINARY],
        $perfArgs,
        $extArgs,
        [$consoleBin, 'cache:clear', '--env=test', '--no-debug', '--no-ansi', '--no-interaction'],
    );
    $cacheProc = proc_open($cacheClearCmd, [STDIN, STDOUT, STDERR], $cachePipes, $projectRoot, $e2eEnv);
    if (!is_resource($cacheProc)) {
        fwrite(STDERR, "[E2E ERROR] Konnte bin/console cache:clear --env=test --no-debug nicht starten.\n");
        exit(1);
    }

    $cacheExit = proc_close($cacheProc);
    if ($cacheExit !== 0) {
        exit($cacheExit);
    }
}

// 2. Isolierte E2E-SQLite-Datenbank und Vite-Manifest initialisieren (falls Skript vorhanden)
$bootstrapScript = $projectRoot.'/scripts/e2e-bootstrap.php';
if (is_file($bootstrapScript)) {
    $bootstrapCmd = array_merge([PHP_BINARY], $perfArgs, $extArgs, [$bootstrapScript]);
    $bootstrapProc = proc_open($bootstrapCmd, [STDIN, STDOUT, STDERR], $bootstrapPipes, $projectRoot, $e2eEnv);
    if (!is_resource($bootstrapProc)) {
        fwrite(STDERR, "[E2E ERROR] Konnte scripts/e2e-bootstrap.php nicht starten.\n");
        exit(1);
    }

    $bootstrapExit = proc_close($bootstrapProc);
    if ($bootstrapExit !== 0) {
        exit($bootstrapExit);
    }
}

// 3. Isolierten PHP-Built-in-Server auf 127.0.0.1:8089 mit gefiltertem Log-Streaming starten
$serverCmd = array_merge(
    [PHP_BINARY, '-d', 'variables_order=EGPCS'],
    $perfArgs,
    $extArgs,
    [
        '-S',
        $host.':'.$port,
        '-t',
        $projectRoot.'/public',
        $projectRoot.'/scripts/e2e-router.php',
    ],
);

$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$serverOutLog = $e2eDir.'/server-stdout.log';
$serverErrLog = $e2eDir.'/server-stderr.log';
@file_put_contents($serverOutLog, '');
@file_put_contents($serverErrLog, '');

$serverDescriptors = [
    0 => ['file', $nullDevice, 'r'],
    1 => ['file', $serverOutLog, 'w'],
    2 => ['file', $serverErrLog, 'w'],
];

/** @var resource|false|null $serverProc */
$serverProc = null;
$stopRequested = false;

$terminateServer = static function () use (&$serverProc): void {
    if (!is_resource($serverProc)) {
        return;
    }

    $procStatus = @proc_get_status($serverProc);
    if (is_array($procStatus) && $procStatus['running']) {
        @proc_terminate($serverProc);
        if (
            PHP_OS_FAMILY === 'Windows'
            && isset($procStatus['pid'])
            && is_int($procStatus['pid'])
            && $procStatus['pid'] > 0
        ) {
            usleep(50_000);
            $afterStatus = @proc_get_status($serverProc);
            if (is_array($afterStatus) && $afterStatus['running']) {
                @exec(sprintf('taskkill /F /T /PID %d >NUL 2>&1', $procStatus['pid']));
            }
        }
    }
};

register_shutdown_function($terminateServer);

if (function_exists('sapi_windows_set_ctrl_handler')) {
    @sapi_windows_set_ctrl_handler(static function (int $event) use (&$stopRequested, $terminateServer): void {
        $stopRequested = true;
        $terminateServer();
    });
}

if (function_exists('pcntl_signal') && function_exists('pcntl_signal_dispatch')) {
    $signalHandler = static function () use (&$stopRequested, $terminateServer): void {
        $stopRequested = true;
        $terminateServer();
    };
    if (defined('SIGTERM')) {
        @pcntl_signal(SIGTERM, $signalHandler);
    }
    if (defined('SIGINT')) {
        @pcntl_signal(SIGINT, $signalHandler);
    }
}

$serverProc = proc_open($serverCmd, $serverDescriptors, $serverPipes, $projectRoot, $e2eEnv);
if (!is_resource($serverProc)) {
    $serverProc = null;
    fwrite(STDERR, sprintf("[E2E ERROR] Konnte PHP-Server auf %s:%d nicht starten.\n", $host, $port));
    exit(1);
}

$outOffset = 0;
$errOffset = 0;
$outBuffer = '';
$errBuffer = '';
$exitCode = -1;

while (true) {
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }

    if ($stopRequested) {
        $terminateServer();
        break;
    }

    $status = proc_get_status($serverProc);

    $outChunk = $readAppendedBytes($serverOutLog, $outOffset);
    if ($outChunk !== '') {
        $outBuffer .= $outChunk;
        $flushErrorLines($outBuffer, false);
    }

    $errChunk = $readAppendedBytes($serverErrLog, $errOffset);
    if ($errChunk !== '') {
        $errBuffer .= $errChunk;
        $flushErrorLines($errBuffer, false);
    }

    if (!$status['running']) {
        $exitCode = $status['exitcode'];
        break;
    }

    usleep(100_000);
}

$closeCode = proc_close($serverProc);
$serverProc = null;
if ($exitCode === -1) {
    $exitCode = $closeCode;
}

$outChunk = $readAppendedBytes($serverOutLog, $outOffset);
if ($outChunk !== '') {
    $outBuffer .= $outChunk;
}
$flushErrorLines($outBuffer, true);

$errChunk = $readAppendedBytes($serverErrLog, $errOffset);
if ($errChunk !== '') {
    $errBuffer .= $errChunk;
}
$flushErrorLines($errBuffer, true);

exit($stopRequested ? 130 : $exitCode);
