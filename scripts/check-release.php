<?php

declare(strict_types=1);

/**
 * Sequenzieller Release- und Abnahme-Runner (`composer check-release`).
 *
 * Fuehrt alle Qualitaets-, Paritaets-, E2E-, Coverage- und Mutation-Stufen
 * streng nacheinander ohne Parallel-Kollisionen mit Live-Fortschrittsausgabe aus
 * und protokolliert die vollstaendige ungekuerzte Ausgabe nach `var/log/check-release.log`.
 */
set_time_limit(0);
ob_implicit_flush(true);

$root = dirname(__DIR__);
chdir($root);

$args = array_slice($argv, 1);
$knownFlags = [
    '--help',
    '--audit',
    '--skip-mariadb',
    '--skip-mutation',
    '--stop-on-failure',
];

$printUsage = static function (): void {
    echo <<<'TXT'
Verwendung:
  php scripts/check-release.php [Optionen]
  composer check-release -- [Optionen]

Optionen:
  --help             Zeigt diese Hilfe an und beendet mit Exit-Code 0.
  --audit            Reicht --audit an scripts/check-all.php weiter (npm audit + composer audit).
  --skip-mariadb     Ueberspringt die MariaDB-Paritaetsstufe (scripts/test-mariadb.php).
  --skip-mutation    Ueberspringt Mutation-Testing (composer test-mutation) fuer schnellere Pre-Push-Laeufe.
  --stop-on-failure  Bricht sofort nach der ersten fehlgeschlagenen Stufe ab.

Sequenzielle Stufen (Standard ohne Skip-Flags, mit Live-Fortschrittsausgabe):
  1. Test-Cache leeren (vor check-all)        php bin/console cache:clear --env=test --no-debug --no-ansi
  2. Qualitaetsgate (scripts/check-all.php)   php scripts/check-all.php [--audit]
  3. MariaDB-Paritaet                         php scripts/test-mariadb.php
  4. Test-Cache leeren (vor Playwright E2E)   php bin/console cache:clear --env=test --no-debug --no-ansi
  5. Playwright Browser-E2E & WCAG 2.1 AA     npm run test:e2e
  6. Domain-Layer Coverage >= 90 %            php scripts/check-domain-coverage.php --min=90
  7. Mutation-Testing                         composer test-mutation
  8. Dev-Cache leeren (Abschluss)             php bin/console cache:clear --no-ansi

Gesamtprotokoll: var/log/check-release.log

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

$withAudit = in_array('--audit', $args, true);
$skipMariadb = in_array('--skip-mariadb', $args, true);
$skipMutation = in_array('--skip-mutation', $args, true);
$stopOnFailure = in_array('--stop-on-failure', $args, true);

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
 * Filtert Routine-Verbindungszeilen des PHP-Built-in-Servers fuer saubere Live-Ausgabe.
 */
$isRoutineWebServerNoise = static fn (string $line): bool => preg_match(
    '/^\[WebServer\]\s+\[[^\]]+\]\s+(?:127\.0\.0\.1:\d+\s+(?:Accepted|Closing|\[(?:2\d\d|3\d\d|404)\]:)|PHP\s+\d+\.\d+\.\d+\s+Development Server\b)/',
    trim($line),
) === 1;

/**
 * Gibt neue vollstaendige Zeilen live aus (filtert HTML-Dumps & WebServer-Rauschen).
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
 * @var list<array{name: string, cmd: string}> $stages
 */
$stages = [];

$stages[] = [
    'name' => 'Test-Cache leeren (vor check-all)',
    'cmd' => $php.' bin/console cache:clear --env=test --no-debug --no-ansi --no-interaction',
];

$stages[] = [
    'name' => $withAudit
        ? 'Qualitaetsgate (scripts/check-all.php --audit)'
        : 'Qualitaetsgate (scripts/check-all.php)',
    'cmd' => $php.' scripts/check-all.php'.($withAudit ? ' --audit' : ''),
];

if (!$skipMariadb) {
    $stages[] = [
        'name' => 'MariaDB-Paritaet (scripts/test-mariadb.php)',
        'cmd' => $php.' scripts/test-mariadb.php',
    ];
}

$stages[] = [
    'name' => 'Test-Cache leeren (vor Playwright E2E)',
    'cmd' => $php.' bin/console cache:clear --env=test --no-debug --no-ansi --no-interaction',
];

$stages[] = [
    'name' => 'Playwright Browser-E2E & WCAG 2.1 AA (npm run test:e2e)',
    'cmd' => 'npm run test:e2e',
];

$stages[] = [
    'name' => 'Domain-Layer Coverage >= 90 % (scripts/check-domain-coverage.php)',
    'cmd' => $php.' scripts/check-domain-coverage.php --min=90',
];

if (!$skipMutation) {
    $stages[] = [
        'name' => 'Mutation-Testing (composer test-mutation)',
        'cmd' => 'composer test-mutation',
    ];
}

$stages[] = [
    'name' => 'Dev-Cache leeren (Abschluss)',
    'cmd' => $php.' bin/console cache:clear --no-ansi --no-interaction',
];

$baseEnv = getenv();
if (!is_array($baseEnv)) {
    $baseEnv = [];
}
$env = array_merge($baseEnv, [
    'COMPOSER_PROCESS_TIMEOUT' => '0',
    'COMPOSER_NO_INTERACTION' => '1',
    'NO_COLOR' => '1',
    'XDEBUG_MODE' => 'off',
    // Stufe 4 leert var/cache/test/ bereits explizit direkt vor Playwright E2E
    'E2E_SKIP_CACHE_CLEAR' => '1',
]);
// Kein CI=true lokal (sonst Playwright retries=1) und kein FORCE_COLOR neben NO_COLOR (vermeidet Node-Warnung).
unset($env['CI'], $env['FORCE_COLOR']);

$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$maxLinesPerFailure = 200;
$totalStages = count($stages);

/** @var list<array{name: string, cmd: string, exitCode: int, duration: float, output: string}> $results */
$results = [];
$stoppedEarly = false;
$totalStart = microtime(true);

$activeFlags = array_values(array_filter([
    $withAudit ? '--audit' : null,
    $skipMariadb ? '--skip-mariadb' : null,
    $skipMutation ? '--skip-mutation' : null,
    $stopOnFailure ? '--stop-on-failure' : null,
], static fn (?string $flag): bool => $flag !== null));

$flagSummary = $activeFlags !== [] ? ' | Optionen: '.implode(' ', $activeFlags) : '';
$emitLine(sprintf('=== RELEASE CHECK RUN (%d Stufen%s) ===', $totalStages, $flagSummary));

foreach ($stages as $index => $stage) {
    $stageNo = $index + 1;
    $outFile = tempnam(sys_get_temp_dir(), 'rel_out_');
    $errFile = tempnam(sys_get_temp_dir(), 'rel_err_');

    if ($outFile === false || $errFile === false) {
        if ($outFile !== false) {
            @unlink($outFile);
        }
        if ($errFile !== false) {
            @unlink($errFile);
        }

        $results[] = [
            'name' => $stage['name'],
            'cmd' => $stage['cmd'],
            'exitCode' => 1,
            'duration' => 0.0,
            'output' => 'Konnte keine temporaere Ausgabedatei erstellen.',
        ];
        $emitLine(sprintf('[%d/%d] %-9s %6.1fs  %s', $stageNo, $totalStages, '[FAIL:1]', 0.0, $stage['name']));

        if ($stopOnFailure) {
            $stoppedEarly = true;
            break;
        }

        continue;
    }

    $descriptors = [
        0 => ['file', $nullDevice, 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];

    $emitLine(sprintf('[%d/%d] [RUN ]            %s', $stageNo, $totalStages, $stage['name']));
    $start = microtime(true);
    $lastLiveOutputAt = $start;
    $outOffset = 0;
    $errOffset = 0;
    $outBuffer = '';
    $errBuffer = '';
    $inHtmlDumpOut = false;
    $inHtmlDumpErr = false;

    try {
        $proc = proc_open($stage['cmd'], $descriptors, $pipes, $root, $env);
        if (!is_resource($proc)) {
            $exitCode = 127;
            $raw = 'proc_open fehlgeschlagen fuer: '.$stage['cmd'];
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
    $clean = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $raw) ?? $raw;

    $results[] = [
        'name' => $stage['name'],
        'cmd' => $stage['cmd'],
        'exitCode' => $exitCode,
        'duration' => $duration,
        'output' => trim($clean),
    ];

    $status = $exitCode === 0 ? '[OK]  ' : sprintf('[FAIL:%d]', $exitCode);
    $emitLine(sprintf('[%d/%d] %-9s %6.1fs  %s', $stageNo, $totalStages, $status, $duration, $stage['name']));

    if ($stopOnFailure && $exitCode !== 0) {
        $stoppedEarly = true;
        $emitLine('Abbruch wegen --stop-on-failure nach fehlgeschlagener Stufe.');
        break;
    }
}

$totalDuration = microtime(true) - $totalStart;
$failed = array_values(array_filter($results, static fn (array $r): bool => $r['exitCode'] !== 0));
$executedCount = count($results);
$passedCount = $executedCount - count($failed);

// Vollstaendiges ungekuerztes Protokoll wegschreiben
$logDir = $root.'/var/log';
$logFile = $logDir.'/check-release.log';
if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
    $logLines = [
        sprintf(
            "Release-Check-Lauf: %s (%.1fs, %d/%d OK%s)\n",
            date('c'),
            $totalDuration,
            $passedCount,
            $executedCount,
            $flagSummary,
        ),
    ];
    foreach ($results as $index => $r) {
        $stageNo = $index + 1;
        $status = $r['exitCode'] === 0 ? 'OK' : 'FAIL('.$r['exitCode'].')';
        $logLines[] = sprintf(
            "=== [%d/%d] [%s] (%.1fs) %s (%s) ===\n%s\n",
            $stageNo,
            $totalStages,
            $status,
            $r['duration'],
            $r['name'],
            $r['cmd'],
            $r['output'] !== '' ? $r['output'] : '(keine Ausgabe)',
        );
    }
    @file_put_contents($logFile, implode("\n", $logLines));
}

$notExecutedCount = $totalStages - $executedCount;
$earlyNote = $stoppedEarly && $notExecutedCount > 0
    ? sprintf(', %d nicht ausgefuehrt (--stop-on-failure)', $notExecutedCount)
    : '';

$emitLine(sprintf(
    "\n=== RELEASE CHECK SUMMARY (%d/%d OK, %d fehlgeschlagen%s, %.1fs) ===",
    $passedCount,
    $executedCount,
    count($failed),
    $earlyNote,
    $totalDuration,
));
$emitLine('Vollstaendiges Protokoll: var/log/check-release.log');

if ($failed === []) {
    $emitLine('Alle Release-Pruefungen erfolgreich.');
    exit(0);
}

$emitLine("\n=== FEHLERDETAILS ===");
foreach ($failed as $r) {
    $emitLine("\n--- {$r['name']} (Exit {$r['exitCode']}) | {$r['cmd']} ---");
    if ($r['output'] === '') {
        $emitLine('(keine Ausgabe)');
        continue;
    }
    $lines = preg_split('/\R/', $r['output']) ?: [$r['output']];
    if (count($lines) > $maxLinesPerFailure) {
        $omitted = count($lines) - $maxLinesPerFailure;
        $emitLine(implode("\n", array_slice($lines, 0, $maxLinesPerFailure)));
        $emitLine("... ({$omitted} weitere Zeilen gekuerzt - komplettes Log in var/log/check-release.log)");
    } else {
        $emitLine($r['output']);
    }
}

exit(1);
