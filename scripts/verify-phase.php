<?php

declare(strict_types=1);

/**
 * Phasen-Abnahme-Runner (`composer verify-phase`).
 *
 * Erkennt geaenderte/ungetrackte Dateien via `git status --porcelain`, fuehrt die
 * Pflicht-Gates und bei Bedarf MariaDB-Paritaet sowie Mutation-Diff-Tests
 * sequenziell mit Live-Fortschrittsausgabe aus und erzeugt bei Fehlern eine
 * kompakte Copy-Paste-Ausgabe (max. 40 relevante Zeilen pro fehlgeschlagenem Schritt)
 * nach stdout und `var/log/verify-phase-failures.log`.
 */
set_time_limit(0);
ob_implicit_flush(true);

$root = dirname(__DIR__);
chdir($root);

$args = array_slice($argv, 1);
$knownFlags = [
    '--help',
    '--with-mariadb',
    '--with-mutation',
    '--skip-e2e',
];

$printUsage = static function (): void {
    echo <<<'TXT'
Verwendung:
  php scripts/verify-phase.php [Optionen]
  composer verify-phase -- [Optionen]

Optionen:
  --help           Zeigt diese Hilfe an und beendet mit Exit-Code 0.
  --with-mariadb   Erzwingt `composer test-mariadb` unabhaengig von geaenderten Dateien.
  --with-mutation  Erzwingt `composer test-mutation-diff` unabhaengig von geaenderten Dateien.
  --skip-e2e       Ueberspringt Test-Cache-Reset und `npm run test:e2e` (klar als SKIP markiert).

Schritte (mit Live-Fortschrittsausgabe):
  - Immer:       composer check-all (19/19)
  - Immer:       composer test-coverage-domain (>= 90%)
  - Immer:       php bin/console cache:clear --env=test --no-debug (vor E2E; ausser mit --skip-e2e)
  - Immer:       npm run test:e2e (Playwright + WCAG, lokal retries=0; ausser mit --skip-e2e)
  - Auto/Flag:   composer test-mariadb (bei Aenderungen in migrations/ oder Infrastructure/Persistence/)
  - Auto/Flag:   composer test-mutation-diff (bei Aenderungen im Scope von infection.json5)

Fehler-Handover-Log: var/log/verify-phase-failures.log

TXT;
};

if (in_array('--help', $args, true)) {
    $printUsage();
    exit(0);
}

$unknownFlags = array_values(array_filter(
    $args,
    static fn (string $arg): bool => !in_array($arg, $knownFlags, true),
));

if ($unknownFlags !== []) {
    fwrite(STDERR, sprintf(
        "[ERROR] Unbekannte Option(en): %s\nNutze `--help` fuer alle gueltigen Optionen.\n",
        implode(', ', $unknownFlags),
    ));
    exit(2);
}

$forceMariadb = in_array('--with-mariadb', $args, true);
$forceMutation = in_array('--with-mutation', $args, true);
$skipE2e = in_array('--skip-e2e', $args, true);

$phpFlags = [];
if (extension_loaded('xdebug')) {
    $phpFlags[] = '-d xdebug.mode=off';
}
if (extension_loaded('pcov')) {
    $phpFlags[] = '-d pcov.enabled=0';
}
$php = escapeshellarg(PHP_BINARY).($phpFlags !== [] ? ' '.implode(' ', $phpFlags) : '');

$emitLine = static function (string $line): void {
    echo $line."\n";
    if (ob_get_level() > 0) {
        @ob_flush();
    }
    flush();
};

/**
 * Normalisiert einen relativen Dateipfad (Forward Slashes, ohne fuehrendes `./`).
 */
$normalizePath = static function (string $path): string {
    $normalized = str_replace('\\', '/', trim($path));
    if (strlen($normalized) >= 2 && $normalized[0] === '"' && $normalized[strlen($normalized) - 1] === '"') {
        $normalized = stripcslashes(substr($normalized, 1, -1));
    }
    while (str_starts_with($normalized, './')) {
        $normalized = substr($normalized, 2);
    }

    return ltrim($normalized, '/');
};

/**
 * Ermittelt geaenderte und ungetrackte Dateien ueber `git status --porcelain`.
 *
 * @return array{files: list<string>, error: ?string}
 */
$detectChangedFiles = static function (string $workDir) use ($normalizePath): array {
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $outFile = tempnam(sys_get_temp_dir(), 'vp_git_out_');
    $errFile = tempnam(sys_get_temp_dir(), 'vp_git_err_');
    if ($outFile === false || $errFile === false) {
        if ($outFile !== false) {
            @unlink($outFile);
        }
        if ($errFile !== false) {
            @unlink($errFile);
        }

        return ['files' => [], 'error' => 'Konnte keine temporaere Datei fuer git status erstellen.'];
    }

    $descriptors = [
        0 => ['file', $nullDevice, 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];

    try {
        $cmd = 'git -c core.quotepath=false status --porcelain -uall';
        $proc = proc_open($cmd, $descriptors, $pipes, $workDir);
        if (!is_resource($proc)) {
            return ['files' => [], 'error' => 'git status konnte nicht gestartet werden.'];
        }
        $exitCode = proc_close($proc);
        $stdout = (string) (@file_get_contents($outFile) ?: '');
        $stderr = trim((string) (@file_get_contents($errFile) ?: ''));
    } finally {
        @unlink($outFile);
        @unlink($errFile);
    }

    if ($exitCode !== 0) {
        return ['files' => [], 'error' => sprintf('git status fehlgeschlagen (Exit %d): %s', $exitCode, $stderr)];
    }

    $files = [];
    $lines = preg_split('/\R/', $stdout) ?: [];
    foreach ($lines as $line) {
        if (strlen($line) < 4) {
            continue;
        }
        $pathPart = substr($line, 3);
        if (str_contains($pathPart, ' -> ')) {
            $renameParts = explode(' -> ', $pathPart, 2);
            foreach ($renameParts as $part) {
                $norm = $normalizePath($part);
                if ($norm !== '') {
                    $files[$norm] = true;
                }
            }
            continue;
        }

        $norm = $normalizePath($pathPart);
        if ($norm !== '') {
            $files[$norm] = true;
        }
    }

    $list = array_keys($files);
    sort($list);

    return ['files' => $list, 'error' => null];
};

/**
 * Entfernt JSON5-Kommentare (`//`, `/* ... *\/`) und abschliessende Kommata ausserhalb von Strings.
 */
$stripJson5 = static function (string $raw): string {
    $length = strlen($raw);
    $result = '';
    $inString = false;
    $quoteChar = '';
    $i = 0;

    while ($i < $length) {
        $char = $raw[$i];
        $next = $i + 1 < $length ? $raw[$i + 1] : '';

        if ($inString) {
            $result .= $char;
            if ($char === '\\' && $next !== '') {
                $result .= $next;
                $i += 2;
                continue;
            }
            if ($char === $quoteChar) {
                $inString = false;
            }
            ++$i;
            continue;
        }

        if ($char === '"' || $char === "'") {
            $inString = true;
            $quoteChar = $char;
            $result .= $char;
            ++$i;
            continue;
        }

        if ($char === '/' && $next === '/') {
            $i += 2;
            while ($i < $length && $raw[$i] !== "\n" && $raw[$i] !== "\r") {
                ++$i;
            }
            continue;
        }

        if ($char === '/' && $next === '*') {
            $i += 2;
            while ($i + 1 < $length && !($raw[$i] === '*' && $raw[$i + 1] === '/')) {
                ++$i;
            }
            $i += 2;
            continue;
        }

        $result .= $char;
        ++$i;
    }

    return preg_replace('/,\s*([}\]])/', '$1', $result) ?? $result;
};

/**
 * Laedt Verzeichnisse und Ausschlussmuster aus `infection.json5`.
 *
 * @return array{directories: list<string>, excludes: list<string>, error: ?string}
 */
$loadInfectionScope = static function (string $projectRoot) use ($stripJson5, $normalizePath): array {
    $configPath = $projectRoot.'/infection.json5';
    if (!is_file($configPath)) {
        return ['directories' => [], 'excludes' => [], 'error' => 'infection.json5 nicht gefunden.'];
    }

    $raw = @file_get_contents($configPath);
    if (!is_string($raw)) {
        return ['directories' => [], 'excludes' => [], 'error' => 'infection.json5 konnte nicht gelesen werden.'];
    }

    try {
        $decoded = json_decode($stripJson5($raw), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['directories' => [], 'excludes' => [], 'error' => 'infection.json5 JSON5-Parse-Fehler: '.$e->getMessage()];
    }

    if (!is_array($decoded) || !isset($decoded['source']) || !is_array($decoded['source'])) {
        return ['directories' => [], 'excludes' => [], 'error' => 'infection.json5 enthaelt kein gueltiges source-Objekt.'];
    }

    $directories = [];
    if (isset($decoded['source']['directories']) && is_array($decoded['source']['directories'])) {
        foreach ($decoded['source']['directories'] as $dir) {
            if (is_string($dir)) {
                $norm = rtrim($normalizePath($dir), '/');
                if ($norm !== '') {
                    $directories[] = $norm;
                }
            }
        }
    }

    $excludes = [];
    if (isset($decoded['source']['excludes']) && is_array($decoded['source']['excludes'])) {
        foreach ($decoded['source']['excludes'] as $exclude) {
            if (is_string($exclude) && trim($exclude) !== '') {
                $excludes[] = trim($exclude);
            }
        }
    }

    return ['directories' => $directories, 'excludes' => $excludes, 'error' => null];
};

/**
 * Prueft, ob eine geaenderte Datei im Mutations-Scope von `infection.json5` liegt.
 *
 * @param list<string> $directories
 * @param list<string> $excludes
 */
$matchesInfectionScope = static function (string $file, array $directories, array $excludes): bool {
    if (!str_ends_with($file, '.php')) {
        return false;
    }

    $inDirectory = false;
    foreach ($directories as $dir) {
        if ($file === $dir || str_starts_with($file, $dir.'/')) {
            $inDirectory = true;
            break;
        }
    }
    if (!$inDirectory) {
        return false;
    }

    foreach ($excludes as $exclude) {
        $isRegex = strlen($exclude) >= 2
            && (
                ($exclude[0] === '/' && strrpos($exclude, '/') > 0)
                || ($exclude[0] === '#' && strrpos($exclude, '#') > 0)
            );
        if ($isRegex) {
            $matched = @preg_match($exclude, $file);
            if ($matched === 1) {
                return false;
            }
            continue;
        }

        $normExclude = rtrim(str_replace('\\', '/', $exclude), '/');
        if ($normExclude !== '' && ($file === $normExclude || str_starts_with($file, $normExclude.'/') || str_contains($file, $normExclude))) {
            return false;
        }
    }

    return true;
};

/**
 * Liest neue Bytes ab einem Byte-Offset aus einer wachsenden Temp-Datei (deadlock-frei unter Windows).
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
 * Erkennt Routine-Verbindungszeilen des PHP-Built-in-Servers (`Accepted`/`Closing`/`2xx`/`3xx`/`404`),
 * laesst echte PHP-Fehler und 5xx-Meldungen aber unveraendert durch.
 */
$isRoutineWebServerNoise = static fn (string $line): bool => preg_match(
    '/^\[WebServer\]\s+\[[^\]]+\]\s+(?:127\.0\.0\.1:\d+\s+(?:Accepted|Closing|\[(?:2\d\d|3\d\d|404)\]:)|PHP\s+\d+\.\d+\.\d+\s+Development Server\b)/',
    trim($line),
) === 1;

/**
 * Gibt neue vollstaendige Zeilen live aus (filtert HTML-Dumps & WebServer-Rauschen und kuerzt ueberlange Zeilen).
 */
$flushLiveBuffer = static function (string &$buffer, bool $flushRemainder, bool &$inHtmlDump, float &$lastOutputAt) use ($emitLine, $isRoutineWebServerNoise): void {
    while (($nlPos = strpos($buffer, "\n")) !== false) {
        $rawLine = substr($buffer, 0, $nlPos);
        $buffer = substr($buffer, $nlPos + 1);

        $clean = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $rawLine) ?? $rawLine;
        $clean = rtrim($clean, "\r\n");

        if (!$inHtmlDump && preg_match('/<!doctype\s+html\b|<html\b/i', $clean) === 1) {
            $inHtmlDump = stripos($clean, '</html>') === false;
            $emitLine('    | [HTML-Antwort in Live-Ausgabe ausgeblendet]');
            $lastOutputAt = microtime(true);
            continue;
        }

        if ($inHtmlDump) {
            if (preg_match('/<\/html>|^(---|===|Failures:|Errors:|Failed\b|Short summary\b)/i', trim($clean)) === 1) {
                $inHtmlDump = false;
                if (stripos($clean, '</html>') !== false) {
                    continue;
                }
            } else {
                continue;
            }
        }

        $trimmed = trim($clean);
        if ($trimmed === '' || $isRoutineWebServerNoise($trimmed)) {
            continue;
        }

        if (strlen($clean) > 180) {
            $clean = substr($clean, 0, 177).'...';
        }

        $emitLine('    | '.$clean);
        $lastOutputAt = microtime(true);
    }

    if ($flushRemainder && trim($buffer) !== '') {
        $clean = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $buffer) ?? $buffer;
        $clean = trim($clean);
        $buffer = '';
        if (!$inHtmlDump && $clean !== '' && !$isRoutineWebServerNoise($clean)) {
            if (strlen($clean) > 180) {
                $clean = substr($clean, 0, 177).'...';
            }
            $emitLine('    | '.$clean);
            $lastOutputAt = microtime(true);
        }
    }
};

/**
 * Entfernt ANSI-Sequenzen, WebServer-Rauschen, riesige HTML-Antworten und verdichtet auf max. 40 relevante Zeilen.
 */
$compactFailureOutput = static function (string $rawOutput, int $maxLines = 40) use ($isRoutineWebServerNoise): string {
    $clean = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $rawOutput) ?? $rawOutput;

    // Grosse HTML-Antwortkoerper ersetzen
    $clean = preg_replace_callback(
        '/<!doctype\s+html\b.*?<\/html>/is',
        static fn (array $m): string => sprintf('[HTML response body stripped: %d bytes]', strlen($m[0])),
        $clean,
    ) ?? $clean;

    $clean = preg_replace_callback(
        '/<html\b[^>]*>.*?<\/html>/is',
        static fn (array $m): string => sprintf('[HTML response body stripped: %d bytes]', strlen($m[0])),
        $clean,
    ) ?? $clean;

    // Abgeschnittene HTML-Dumps ohne schliessendes </html> entfernen, ohne Folgesektionen zu verschlucken
    $clean = preg_replace_callback(
        '/(?:<!doctype\s+html\b|<html\b[^>]*>)(?:(?!\R(?:---|===|Failures:|Errors:|Failed\b|Short summary\b)).)*/is',
        static fn (array $m): string => sprintf('[Truncated HTML response body stripped: %d bytes]', strlen($m[0])),
        $clean,
    ) ?? $clean;

    // Falls aus check-all.php: direkt ab FEHLERDETAILS starten
    $detailsMarker = '=== FEHLERDETAILS ===';
    $detailsPos = strpos($clean, $detailsMarker);
    if ($detailsPos !== false) {
        $clean = substr($clean, $detailsPos);
    }

    $rawLines = preg_split('/\R/', trim($clean)) ?: [];
    $normalizedLines = [];
    $blankRun = 0;

    foreach ($rawLines as $line) {
        if ($isRoutineWebServerNoise($line)) {
            continue;
        }

        $trimmedRight = rtrim($line);

        // Ueberlange HTML-/SVG-Zeilen kuerzen
        if (strlen($trimmedRight) > 300 && preg_match('/<[a-zA-Z!\/][^>]*>/', $trimmedRight) === 1) {
            $trimmedRight = sprintf('[Markup line stripped: %d bytes]', strlen($trimmedRight));
        } elseif (strlen($trimmedRight) > 400) {
            $trimmedRight = substr($trimmedRight, 0, 380).' ...[truncated]';
        }

        if ($trimmedRight === '') {
            ++$blankRun;
            if ($blankRun > 1) {
                continue;
            }
        } else {
            $blankRun = 0;
        }

        $normalizedLines[] = $trimmedRight;
    }

    if ($normalizedLines === []) {
        return '(keine Ausgabe)';
    }

    if (count($normalizedLines) <= $maxLines) {
        return implode("\n", $normalizedLines);
    }

    $relevantPattern = '/(FAIL|ERROR|Error:|Exception|AssertionError|Failed asserting|Expected|Received|Timeout|violations|axe|WCAG|MSI|Coverage|SQLSTATE|PHPStan|Deptrac|Rector|CS-Fixer|Syntax error|ParseError|Tests:|Failures:|Errors:|Skipped:|===|^---\s|\.(?:php|ts|js|mjs|twig|css|yaml|neon|json5?):\d+)/i';

    $relevantIndices = [];
    $count = count($normalizedLines);
    for ($i = 0; $i < $count; ++$i) {
        if (preg_match($relevantPattern, $normalizedLines[$i]) === 1) {
            $relevantIndices[$i] = true;
            if (
                $i + 1 < $count
                && $normalizedLines[$i + 1] !== ''
                && preg_match('/^(---\s|Failed|Error:|Exception|SQLSTATE)/i', $normalizedLines[$i]) === 1
            ) {
                $relevantIndices[$i + 1] = true;
            }
        }
    }

    if (count($relevantIndices) >= 5) {
        ksort($relevantIndices);
        $selected = array_map(
            static fn (int $idx): string => $normalizedLines[$idx],
            array_keys($relevantIndices),
        );
    } else {
        $selected = $normalizedLines;
    }

    if (count($selected) <= $maxLines) {
        return implode("\n", $selected);
    }

    $headCount = 25;
    $tailCount = $maxLines - $headCount - 1;
    if ($tailCount < 1) {
        $headCount = max(1, $maxLines - 1);
        $tailCount = 0;
    }

    $omitted = count($selected) - $headCount - $tailCount;
    $compact = array_slice($selected, 0, $headCount);
    $compact[] = sprintf('... (%d weitere Zeilen gekuerzt)', $omitted);
    if ($tailCount > 0) {
        $compact = array_merge($compact, array_slice($selected, -$tailCount));
    }

    return implode("\n", $compact);
};

// -------------------------------------------------------------------------
// 1. AENDERUNGEN ERKENNEN & SCHRITTE PLANEN
// -------------------------------------------------------------------------
$gitResult = $detectChangedFiles($root);
$changedFiles = $gitResult['files'];

$mariadbTriggers = [];
foreach ($changedFiles as $file) {
    if (
        str_starts_with($file, 'migrations/')
        || str_contains($file, '/migrations/')
        || str_contains($file, 'Infrastructure/Persistence/')
    ) {
        $mariadbTriggers[] = $file;
    }
}

$infectionScope = $loadInfectionScope($root);
$mutationTriggers = [];
if ($infectionScope['error'] === null) {
    foreach ($changedFiles as $file) {
        if ($matchesInfectionScope($file, $infectionScope['directories'], $infectionScope['excludes'])) {
            $mutationTriggers[] = $file;
        }
    }
}

$runMariadb = $forceMariadb || $mariadbTriggers !== [];
$runMutation = $forceMutation || $mutationTriggers !== [];

/** @var list<array{name: string, cmd: string, skipReason: ?string}> $steps */
$steps = [
    [
        'name' => 'composer check-all (19/19)',
        'cmd' => 'composer check-all',
        'skipReason' => null,
    ],
    [
        'name' => 'composer test-coverage-domain (>= 90%)',
        'cmd' => 'composer test-coverage-domain',
        'skipReason' => null,
    ],
    [
        'name' => 'Test-Cache leeren (vor Playwright E2E)',
        'cmd' => $php.' bin/console cache:clear --env=test --no-debug --no-ansi --no-interaction',
        'skipReason' => $skipE2e ? '--skip-e2e' : null,
    ],
    [
        'name' => 'npm run test:e2e (Playwright + WCAG)',
        'cmd' => 'npm run test:e2e',
        'skipReason' => $skipE2e ? '--skip-e2e' : null,
    ],
];

if ($runMariadb) {
    $steps[] = [
        'name' => 'composer test-mariadb (MariaDB-Paritaet)',
        'cmd' => 'composer test-mariadb',
        'skipReason' => null,
    ];
}

if ($runMutation) {
    $steps[] = [
        'name' => 'composer test-mutation-diff (Mutation-Scope)',
        'cmd' => 'composer test-mutation-diff',
        'skipReason' => null,
    ];
}

$mariadbReason = $forceMariadb
    ? 'RUN (--with-mariadb)'
    : ($mariadbTriggers !== []
        ? sprintf('RUN (auto: %d Datei(en), z. B. %s)', count($mariadbTriggers), $mariadbTriggers[0])
        : 'SKIP (keine Aenderung in migrations/ oder Infrastructure/Persistence/)');

$mutationReason = $forceMutation
    ? 'RUN (--with-mutation)'
    : ($infectionScope['error'] !== null
        ? sprintf('SKIP (%s)', $infectionScope['error'])
        : ($mutationTriggers !== []
            ? sprintf('RUN (auto: %d Datei(en), z. B. %s)', count($mutationTriggers), $mutationTriggers[0])
            : 'SKIP (keine Aenderung im Scope von infection.json5)'));

$emitLine(sprintf('=== VERIFY PHASE (%d Schritte, %d geaenderte/ungetrackte Datei(en)) ===', count($steps), count($changedFiles)));
if ($gitResult['error'] !== null) {
    $emitLine('[WARN] '.$gitResult['error']);
}
$emitLine('  E2E:      '.($skipE2e ? 'SKIP (--skip-e2e)' : 'RUN (inkl. Test-Cache-Reset, retries=0)'));
$emitLine('  MariaDB:  '.$mariadbReason);
$emitLine('  Mutation: '.$mutationReason);
$emitLine('');

// -------------------------------------------------------------------------
// 2. SCHRITTE SEQUENZIELL MIT LIVE-FORTSCHRITT AUSFUEHREN
// -------------------------------------------------------------------------
$baseEnv = getenv();
if (!is_array($baseEnv)) {
    $baseEnv = [];
}
$env = array_merge($baseEnv, [
    'XDEBUG_MODE' => 'off',
    'NO_COLOR' => '1',
    'COMPOSER_NO_INTERACTION' => '1',
    'COMPOSER_PROCESS_TIMEOUT' => '0',
    'E2E_SKIP_CACHE_CLEAR' => '1',
]);
// Lokal kein CI=true (sonst Playwright retries=1) und kein FORCE_COLOR neben NO_COLOR (vermeidet Node-Warnung).
unset($env['CI'], $env['FORCE_COLOR']);

$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$totalSteps = count($steps);

/** @var list<array{name: string, cmd: string, exitCode: int, skipped: bool, skipReason: ?string, duration: float, output: string}> $results */
$results = [];
$totalStart = microtime(true);

foreach ($steps as $index => $step) {
    $stepNo = $index + 1;

    if ($step['skipReason'] !== null) {
        $results[] = [
            'name' => $step['name'],
            'cmd' => $step['cmd'],
            'exitCode' => 0,
            'skipped' => true,
            'skipReason' => $step['skipReason'],
            'duration' => 0.0,
            'output' => '',
        ];
        $emitLine(sprintf('[%d/%d] %-6s %6.1fs  %s (%s)', $stepNo, $totalSteps, '[SKIP]', 0.0, $step['name'], $step['skipReason']));
        continue;
    }

    $outFile = tempnam(sys_get_temp_dir(), 'vp_out_');
    $errFile = tempnam(sys_get_temp_dir(), 'vp_err_');

    if ($outFile === false || $errFile === false) {
        if ($outFile !== false) {
            @unlink($outFile);
        }
        if ($errFile !== false) {
            @unlink($errFile);
        }

        $results[] = [
            'name' => $step['name'],
            'cmd' => $step['cmd'],
            'exitCode' => 1,
            'skipped' => false,
            'skipReason' => null,
            'duration' => 0.0,
            'output' => 'Konnte keine temporaere Ausgabedatei erstellen.',
        ];
        $emitLine(sprintf('[%d/%d] %-6s %6.1fs  %s', $stepNo, $totalSteps, '[FAIL]', 0.0, $step['name']));
        continue;
    }

    $descriptors = [
        0 => ['file', $nullDevice, 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];

    $emitLine(sprintf('[%d/%d] [RUN ]         %s', $stepNo, $totalSteps, $step['name']));
    $start = microtime(true);
    $lastLiveOutputAt = $start;
    $outOffset = 0;
    $errOffset = 0;
    $outBuffer = '';
    $errBuffer = '';
    $inHtmlDumpOut = false;
    $inHtmlDumpErr = false;

    try {
        $proc = proc_open($step['cmd'], $descriptors, $pipes, $root, $env);
        if (!is_resource($proc)) {
            $exitCode = 127;
            $raw = 'proc_open fehlgeschlagen fuer: '.$step['cmd'];
        } else {
            $exitCode = -1;
            while (true) {
                $status = proc_get_status($proc);

                $outChunk = $readAppendedBytes($outFile, $outOffset);
                if ($outChunk !== '') {
                    $outBuffer .= $outChunk;
                    $flushLiveBuffer($outBuffer, false, $inHtmlDumpOut, $lastLiveOutputAt);
                }

                $errChunk = $readAppendedBytes($errFile, $errOffset);
                if ($errChunk !== '') {
                    $errBuffer .= $errChunk;
                    $flushLiveBuffer($errBuffer, false, $inHtmlDumpErr, $lastLiveOutputAt);
                }

                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }

                if (microtime(true) - $lastLiveOutputAt >= 15.0) {
                    $emitLine(sprintf('    | ... laeuft noch (%.0fs)', microtime(true) - $start));
                    $lastLiveOutputAt = microtime(true);
                }

                usleep(250_000);
            }

            $closeCode = proc_close($proc);
            if ($exitCode === -1) {
                $exitCode = $closeCode;
            }

            // Letzte geschriebene Bytes nach Prozessende noch live ausgeben
            $outChunk = $readAppendedBytes($outFile, $outOffset);
            if ($outChunk !== '') {
                $outBuffer .= $outChunk;
            }
            $flushLiveBuffer($outBuffer, true, $inHtmlDumpOut, $lastLiveOutputAt);

            $errChunk = $readAppendedBytes($errFile, $errOffset);
            if ($errChunk !== '') {
                $errBuffer .= $errChunk;
            }
            $flushLiveBuffer($errBuffer, true, $inHtmlDumpErr, $lastLiveOutputAt);

            $stdout = (string) (@file_get_contents($outFile) ?: '');
            $stderr = (string) (@file_get_contents($errFile) ?: '');
            $raw = trim($stdout.($stdout !== '' && $stderr !== '' ? "\n" : '').$stderr);
        }
    } finally {
        @unlink($outFile);
        @unlink($errFile);
    }

    $duration = microtime(true) - $start;
    $results[] = [
        'name' => $step['name'],
        'cmd' => $step['cmd'],
        'exitCode' => $exitCode,
        'skipped' => false,
        'skipReason' => null,
        'duration' => $duration,
        'output' => $raw,
    ];

    $status = $exitCode === 0 ? '[OK]' : '[FAIL]';
    $emitLine(sprintf('[%d/%d] %-6s %6.1fs  %s', $stepNo, $totalSteps, $status, $duration, $step['name']));
}

$totalDuration = microtime(true) - $totalStart;
$skippedResults = array_values(array_filter($results, static fn (array $r): bool => $r['skipped']));
$executedResults = array_values(array_filter($results, static fn (array $r): bool => !$r['skipped']));
$failedResults = array_values(array_filter($executedResults, static fn (array $r): bool => $r['exitCode'] !== 0));
$passedCount = count($executedResults) - count($failedResults);

$emitLine(sprintf(
    "\n=== VERIFY PHASE SUMMARY (%d/%d OK, %d fehlgeschlagen, %d uebersprungen, %.1fs) ===",
    $passedCount,
    count($executedResults),
    count($failedResults),
    count($skippedResults),
    $totalDuration,
));

$failureLogFile = $root.'/var/log/verify-phase-failures.log';

if ($failedResults === []) {
    if (is_file($failureLogFile)) {
        @unlink($failureLogFile);
    }
    $emitLine('Alle ausgefuehrten Pruefungen erfolgreich.');
    exit(0);
}

// -------------------------------------------------------------------------
// 3. KOMPAKTE FEHLER-AUSGABE FUER AI-HANDOVER
// -------------------------------------------------------------------------
$handoverLines = [
    '=== COPY FOR ANTIGRAVITY ===',
    sprintf(
        'verify-phase failed: %d/%d executed passed, %d failed, %d skipped (%.1fs) | %s',
        $passedCount,
        count($executedResults),
        count($failedResults),
        count($skippedResults),
        $totalDuration,
        date('c'),
    ),
];

foreach ($failedResults as $r) {
    $handoverLines[] = '';
    $handoverLines[] = sprintf('--- [FAIL:%d] %s (%.1fs) | %s ---', $r['exitCode'], $r['name'], $r['duration'], $r['cmd']);
    $handoverLines[] = $compactFailureOutput($r['output'], 40);
}

$handoverLines[] = '';
$handoverLines[] = '=== END COPY FOR ANTIGRAVITY ===';

$handoverText = implode("\n", $handoverLines)."\n";

$logDir = dirname($failureLogFile);
if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
    @file_put_contents($failureLogFile, $handoverText);
}

$emitLine('');
echo $handoverText;
$emitLine('Fehler-Handover gespeichert unter: var/log/verify-phase-failures.log');

exit(1);
