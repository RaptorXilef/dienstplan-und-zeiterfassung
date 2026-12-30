<?php

declare(strict_types=1);

/**
 * Intelligenter Auto-Fix-Runner (`composer fix` / `composer fix-all`).
 *
 * Erkennt im Standardmodus geaenderte/ungetrackte Dateien via
 * `git -c core.quotepath=false status --porcelain -uall` und fuehrt nur die
 * jeweils passenden Tools in der richtigen Reihenfolge mit Live-Ausgabe aus:
 *   1. Rector (nur src/, tests/ ohne tests/bootstrap.php gemaess rector.php)
 *   2. PHP-CS-Fixer (nach Rector; Schnittmenge mit .php-cs-fixer.dist.php)
 *   3. Twig CS Fixer (nur templates/*.twig; in --all per --with-twig)
 *   4. Biome (nur von biome.json erfasste Dateien)
 *
 * Alle PHP-Werkzeuge laufen mit XDEBUG_MODE=off bzw. `-d xdebug.mode=off` und `-d pcov.enabled=0`.
 */
set_time_limit(0);
ob_implicit_flush(true);

$root = dirname(__DIR__);
chdir($root);

$args = array_slice($argv, 1);
$knownFlags = [
    '--help',
    '--all',
    '--no-rector',
    '--with-twig',
];

$printUsage = static function (): void {
    echo <<<'TXT'
Verwendung:
  php scripts/fix-smart.php [Optionen]
  composer fix [-- [Optionen]]
  composer fix-all [-- [Optionen]]

Optionen:
  --help       Zeigt diese Hilfe an und beendet mit Exit-Code 0.
  --all        Fuehrt alle aktiven Fixer auf dem gesamten Repository aus
               (Twig CS Fixer nur mit --with-twig).
  --no-rector  Ueberspringt Rector (reiner Formatierungsmodus).
  --with-twig  Bezieht im Modus --all zusaetzlich `twig-cs-fixer` auf templates/ ein.
               (Im Standardmodus werden geaenderte templates/*.twig automatisch korrigiert.)

Reihenfolge & Routing (alle PHP-Tools mit XDEBUG_MODE=off & pcov.enabled=0, Live-Ausgabe):
1. Rector        (.php in src/, tests/ ohne tests/bootstrap.php gemaess rector.php)
2. PHP-CS-Fixer  (.php in config/, public/, src/, tests/ gemaess .php-cs-fixer.dist.php)
3. Twig CS Fixer (.twig in templates/ gemaess .twig-cs-fixer.dist.php)
4. Biome         (.ts, .js, .mjs, .cjs, .css, .json, .json5, Unterverzeichnis-*.md gemaess biome.json)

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

$allMode = in_array('--all', $args, true);
$noRector = in_array('--no-rector', $args, true);
$withTwig = in_array('--with-twig', $args, true);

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
 * Formatiert eine Dateianzahl korrekt im Singular/Plural.
 */
$formatCount = static fn (int $count): string => $count === 1 ? '1 Datei' : sprintf('%d Dateien', $count);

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
 * Prueft, ob ein Pfad in einem ignorierten Verzeichnis liegt.
 */
$isIgnoredPath = static function (string $path): bool {
    $ignoredPrefixes = [
        'vendor/',
        'node_modules/',
        'public/build/',
        'public/bundles/',
        'var/',
        '.cache/',
        '.serena/',
        'playwright-report/',
        'test-results/',
        'dist/',
        'data/',
        '_Notizen/',
        '.notizen/',
    ];

    foreach ($ignoredPrefixes as $prefix) {
        if (str_starts_with($path, $prefix)) {
            return true;
        }
    }

    return false;
};

/**
 * Ermittelt existierende geaenderte und ungetrackte Dateien ueber `git status --porcelain`.
 *
 * @return array{files: list<string>, error: ?string}
 */
$detectChangedFiles = static function (string $workDir) use ($normalizePath, $isIgnoredPath): array {
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $outFile = tempnam(sys_get_temp_dir(), 'fs_git_out_');
    $errFile = tempnam(sys_get_temp_dir(), 'fs_git_err_');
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
        $status = substr($line, 0, 2);
        if (str_contains($status, 'D') && !str_contains($status, 'R') && !str_contains($status, 'C')) {
            continue;
        }

        $pathPart = substr($line, 3);
        if (str_contains($pathPart, ' -> ')) {
            $renameParts = explode(' -> ', $pathPart, 2);
            $pathPart = $renameParts[1];
        }

        $norm = $normalizePath($pathPart);
        if ($norm === '' || $isIgnoredPath($norm)) {
            continue;
        }
        if (!is_file($workDir.'/'.$norm)) {
            continue;
        }

        $files[$norm] = true;
    }

    $list = array_keys($files);
    sort($list);

    return ['files' => $list, 'error' => null];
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
 * Gibt neue vollstaendige Zeilen live aus (entfernt ANSI-Codes und kuerzt ueberlange Zeilen).
 */
$flushLiveBuffer = static function (string &$buffer, bool $flushRemainder, float &$lastOutputAt) use ($emitLine): void {
    while (($nlPos = strpos($buffer, "\n")) !== false) {
        $rawLine = substr($buffer, 0, $nlPos);
        $buffer = substr($buffer, $nlPos + 1);

        $clean = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $rawLine) ?? $rawLine;
        $clean = rtrim($clean, "\r\n");

        if (trim($clean) === '') {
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
        if ($clean !== '') {
            if (strlen($clean) > 180) {
                $clean = substr($clean, 0, 177).'...';
            }
            $emitLine('    | '.$clean);
            $lastOutputAt = microtime(true);
        }
    }
};

/**
 * Entfernt ANSI-Sequenzen und kuerzt Fehlerausgaben auf eine kompakte Zeilenzahl.
 */
$compactErrorOutput = static function (string $rawOutput, int $maxLines = 30): string {
    $clean = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $rawOutput) ?? $rawOutput;
    $lines = preg_split('/\R/', trim($clean)) ?: [];
    $filtered = array_values(array_filter($lines, static fn (string $l): bool => trim($l) !== ''));

    if ($filtered === []) {
        return '(keine Ausgabe)';
    }

    if (count($filtered) <= $maxLines) {
        return implode("\n", $filtered);
    }

    $omitted = count($filtered) - $maxLines;
    $tail = array_slice($filtered, -$maxLines);
    array_unshift($tail, sprintf('... (%d vorherige Zeilen gekuerzt)', $omitted));

    return implode("\n", $tail);
};

/**
 * Teilt Dateilisten in Chunks auf, um Windows-Kommandozeilenlimits sicher einzuhalten.
 *
 * @param list<string> $files
 *
 * @return list<list<string>>
 */
$chunkFilesForCommand = static function (array $files, int $maxFiles = 50, int $maxCmdChars = 4000): array {
    $chunks = [];
    $current = [];
    $currentChars = 0;

    foreach ($files as $file) {
        $argLen = strlen(escapeshellarg($file)) + 1;
        if ($current !== [] && (count($current) >= $maxFiles || $currentChars + $argLen > $maxCmdChars)) {
            $chunks[] = $current;
            $current = [];
            $currentChars = 0;
        }
        $current[] = $file;
        $currentChars += $argLen;
    }

    if ($current !== []) {
        $chunks[] = $current;
    }

    return $chunks;
};

/**
 * Prueft, ob eine Datei im Rector-Scope liegt (`rector.php`: nur `src/` und `tests/` ohne `tests/bootstrap.php`).
 */
$isRectorFile = static function (string $file): bool {
    if (!str_ends_with($file, '.php')) {
        return false;
    }
    if ($file === 'tests/bootstrap.php') {
        return false;
    }

    return str_starts_with($file, 'src/') || str_starts_with($file, 'tests/');
};

/**
 * Prueft, ob eine Datei im PHP-CS-Fixer-Scope liegt (`.php-cs-fixer.dist.php`).
 */
$isPhpCsFixerFile = static function (string $file): bool {
    if (!str_ends_with($file, '.php')) {
        return false;
    }

    $inDir = str_starts_with($file, 'config/')
        || str_starts_with($file, 'public/')
        || str_starts_with($file, 'src/')
        || str_starts_with($file, 'tests/');

    if (!$inDir) {
        return false;
    }

    $basename = basename($file);
    if ($basename === 'bundles.php' || $basename === 'reference.php') {
        return false;
    }

    return true;
};

/**
 * Prueft, ob eine Datei eine Twig-Template-Datei unter `templates/` ist.
 */
$isTwigFile = static fn (string $file): bool => str_starts_with($file, 'templates/') && str_ends_with($file, '.twig');

/**
 * Prueft, ob eine Datei von `biome.json` abgedeckt wird.
 * Hinweis: `!!*.md` in `biome.json` schliesst nur Root-`*.md` aus (z. B. `README.md`),
 * waehrend verschachtelte Unterverzeichnis-.md-Dateien (z. B. in `docs/`) von Biome geprueft werden.
 * Lock-/Composer-Dateien sind in `biome.json` ebenfalls explizit ausgeschlossen.
 */
$isBiomeFile = static function (string $file): bool {
    $allowedExtensions = ['ts', 'js', 'mjs', 'cjs', 'css', 'json', 'json5', 'md'];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExtensions, true)) {
        return false;
    }

    // Root-level *.md ist in biome.json per "!!*.md" ausgeschlossen und wuerde mit Exit 1 abbrechen.
    if ($ext === 'md' && !str_contains($file, '/')) {
        return false;
    }

    $excludedFiles = [
        'composer.json',
        'composer.lock',
        'symfony.lock',
        'package-lock.json',
    ];
    if (in_array(basename($file), $excludedFiles, true) && !str_contains($file, '/')) {
        return false;
    }

    if (str_ends_with($file, '.min.css') || str_ends_with($file, '.min.js')) {
        return false;
    }

    return true;
};

// -------------------------------------------------------------------------
// 1. DATEIEN ERMITTELN & SCHRITTE PLANEN
// -------------------------------------------------------------------------
$changedFiles = [];
if (!$allMode) {
    $gitResult = $detectChangedFiles($root);
    if ($gitResult['error'] !== null) {
        fwrite(STDERR, '[ERROR] '.$gitResult['error']."\n");
        exit(1);
    }
    $changedFiles = $gitResult['files'];
    $emitLine(sprintf('=== FIX SMART (changed-files, %s) ===', $formatCount(count($changedFiles))));
} else {
    $emitLine('=== FIX SMART (--all) ===');
}

$rectorFiles = [];
$phpCsFiles = [];
$twigFiles = [];
$biomeFiles = [];

if (!$allMode) {
    foreach ($changedFiles as $file) {
        if ($isRectorFile($file)) {
            $rectorFiles[] = $file;
        }
        if ($isPhpCsFixerFile($file)) {
            $phpCsFiles[] = $file;
        }
        if ($isTwigFile($file)) {
            $twigFiles[] = $file;
        }
        if ($isBiomeFile($file)) {
            $biomeFiles[] = $file;
        }
    }
}

/**
 * @var list<array{
 *     label: string,
 *     commands: list<string>,
 *     skipReason: ?string
 * }> $steps
 */
$steps = [];

// Step 1: Rector
if ($noRector) {
    $steps[] = [
        'label' => 'Rector',
        'commands' => [],
        'skipReason' => '--no-rector',
    ];
} elseif (!is_file($root.'/vendor/bin/rector')) {
    $steps[] = [
        'label' => 'Rector',
        'commands' => [],
        'skipReason' => 'vendor/bin/rector nicht gefunden',
    ];
} elseif ($allMode) {
    $steps[] = [
        'label' => 'Rector (vollstaendiger Lauf)',
        'commands' => [$php.' vendor/bin/rector process --no-progress-bar --no-ansi'],
        'skipReason' => null,
    ];
} elseif ($rectorFiles === []) {
    $steps[] = [
        'label' => 'Rector',
        'commands' => [],
        'skipReason' => 'keine geaenderten .php-Dateien in src/ oder tests/',
    ];
} else {
    $chunks = $chunkFilesForCommand($rectorFiles);
    $commands = array_map(
        static fn (array $chunk): string => $php.' vendor/bin/rector process --no-progress-bar --no-ansi '.implode(' ', array_map('escapeshellarg', $chunk)),
        $chunks,
    );
    $chunkSuffix = count($chunks) > 1 ? sprintf(', %d Chunks', count($chunks)) : '';
    $steps[] = [
        'label' => sprintf('Rector (%s%s)', $formatCount(count($rectorFiles)), $chunkSuffix),
        'commands' => $commands,
        'skipReason' => null,
    ];
}

// Step 2: PHP-CS-Fixer (immer NACH Rector!)
$phpCsConfigFlag = is_file($root.'/.php-cs-fixer.php')
    ? ' --config=.php-cs-fixer.php'
    : (is_file($root.'/.php-cs-fixer.dist.php') ? ' --config=.php-cs-fixer.dist.php' : '');

if (!is_file($root.'/vendor/bin/php-cs-fixer')) {
    $steps[] = [
        'label' => 'PHP-CS-Fixer',
        'commands' => [],
        'skipReason' => 'vendor/bin/php-cs-fixer nicht gefunden',
    ];
} elseif ($allMode) {
    $steps[] = [
        'label' => 'PHP-CS-Fixer (vollstaendiger Lauf)',
        'commands' => [$php.' vendor/bin/php-cs-fixer fix'.$phpCsConfigFlag.' --show-progress=none --no-ansi --no-interaction'],
        'skipReason' => null,
    ];
} elseif ($phpCsFiles === []) {
    $steps[] = [
        'label' => 'PHP-CS-Fixer',
        'commands' => [],
        'skipReason' => 'keine geaenderten .php-Dateien im Scope von .php-cs-fixer.dist.php',
    ];
} else {
    $chunks = $chunkFilesForCommand($phpCsFiles);
    $commands = array_map(
        static fn (array $chunk): string => $php.' vendor/bin/php-cs-fixer fix'.$phpCsConfigFlag.' --path-mode=intersection --show-progress=none --no-ansi --no-interaction -- '.implode(' ', array_map('escapeshellarg', $chunk)),
        $chunks,
    );
    $chunkSuffix = count($chunks) > 1 ? sprintf(', %d Chunks', count($chunks)) : '';
    $steps[] = [
        'label' => sprintf('PHP-CS-Fixer (%s%s)', $formatCount(count($phpCsFiles)), $chunkSuffix),
        'commands' => $commands,
        'skipReason' => null,
    ];
}

// Step 3: Twig CS Fixer
if (!is_file($root.'/vendor/bin/twig-cs-fixer')) {
    $steps[] = [
        'label' => 'Twig CS Fixer',
        'commands' => [],
        'skipReason' => 'vendor/bin/twig-cs-fixer nicht gefunden',
    ];
} elseif ($allMode) {
    if ($withTwig) {
        $steps[] = [
            'label' => 'Twig CS Fixer (templates/)',
            'commands' => [$php.' vendor/bin/twig-cs-fixer lint --fix --no-ansi templates'],
            'skipReason' => null,
        ];
    } else {
        $steps[] = [
            'label' => 'Twig CS Fixer',
            'commands' => [],
            'skipReason' => 'in --all optional (nutze --with-twig)',
        ];
    }
} elseif ($twigFiles === []) {
    $steps[] = [
        'label' => 'Twig CS Fixer',
        'commands' => [],
        'skipReason' => 'keine geaenderten .twig-Dateien',
    ];
} else {
    $chunks = $chunkFilesForCommand($twigFiles);
    $commands = array_map(
        static fn (array $chunk): string => $php.' vendor/bin/twig-cs-fixer lint --fix --no-ansi '.implode(' ', array_map('escapeshellarg', $chunk)),
        $chunks,
    );
    $chunkSuffix = count($chunks) > 1 ? sprintf(', %d Chunks', count($chunks)) : '';
    $steps[] = [
        'label' => sprintf('Twig CS Fixer (%s%s)', $formatCount(count($twigFiles)), $chunkSuffix),
        'commands' => $commands,
        'skipReason' => null,
    ];
}

// Step 4: Biome
if ($allMode) {
    $steps[] = [
        'label' => 'Biome (vollstaendiger Lauf)',
        'commands' => ['npx biome check --write --colors=off .'],
        'skipReason' => null,
    ];
} elseif ($biomeFiles === []) {
    $steps[] = [
        'label' => 'Biome',
        'commands' => [],
        'skipReason' => 'keine geaenderten JS/TS/CSS/JSON/MD-Dateien',
    ];
} else {
    $chunks = $chunkFilesForCommand($biomeFiles);
    $commands = array_map(
        static fn (array $chunk): string => 'npx biome check --write --colors=off '.implode(' ', array_map('escapeshellarg', $chunk)),
        $chunks,
    );
    $chunkSuffix = count($chunks) > 1 ? sprintf(', %d Chunks', count($chunks)) : '';
    $steps[] = [
        'label' => sprintf('Biome (%s%s)', $formatCount(count($biomeFiles)), $chunkSuffix),
        'commands' => $commands,
        'skipReason' => null,
    ];
}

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
]);
// Kein FORCE_COLOR neben NO_COLOR setzen (vermeidet Node-Warnung bei Biome).
unset($env['FORCE_COLOR']);

$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$totalSteps = count($steps);

/** @var list<array{label: string, exitCode: int, skipped: bool, duration: float, output: string}> $results */
$results = [];
$totalStart = microtime(true);

foreach ($steps as $index => $step) {
    $stepNo = $index + 1;

    if ($step['skipReason'] !== null) {
        $results[] = [
            'label' => $step['label'],
            'exitCode' => 0,
            'skipped' => true,
            'duration' => 0.0,
            'output' => '',
        ];
        $emitLine(sprintf('[%d/%d] %-6s %5.1fs  %s (%s)', $stepNo, $totalSteps, '[SKIP]', 0.0, $step['label'], $step['skipReason']));
        continue;
    }

    $emitLine(sprintf('[%d/%d] [RUN ]        %s', $stepNo, $totalSteps, $step['label']));
    $stepStart = microtime(true);
    $lastLiveOutputAt = $stepStart;
    $stepExitCode = 0;
    $stepOutputParts = [];
    $chunkTotal = count($step['commands']);

    foreach ($step['commands'] as $chunkIdx => $cmd) {
        if ($chunkTotal > 1) {
            $emitLine(sprintf('    | [Chunk %d/%d]', $chunkIdx + 1, $chunkTotal));
            $lastLiveOutputAt = microtime(true);
        }

        $outFile = tempnam(sys_get_temp_dir(), 'fs_out_');
        $errFile = tempnam(sys_get_temp_dir(), 'fs_err_');

        if ($outFile === false || $errFile === false) {
            if ($outFile !== false) {
                @unlink($outFile);
            }
            if ($errFile !== false) {
                @unlink($errFile);
            }
            $stepExitCode = 1;
            $stepOutputParts[] = 'Konnte keine temporaere Ausgabedatei erstellen.';
            continue;
        }

        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['file', $errFile, 'w'],
        ];

        $outOffset = 0;
        $errOffset = 0;
        $outBuffer = '';
        $errBuffer = '';

        try {
            $proc = proc_open($cmd, $descriptors, $pipes, $root, $env);
            if (!is_resource($proc)) {
                $exitCode = 127;
                $raw = 'proc_open fehlgeschlagen fuer: '.$cmd;
            } else {
                $exitCode = -1;
                while (true) {
                    $status = proc_get_status($proc);

                    $outChunk = $readAppendedBytes($outFile, $outOffset);
                    if ($outChunk !== '') {
                        $outBuffer .= $outChunk;
                        $flushLiveBuffer($outBuffer, false, $lastLiveOutputAt);
                    }

                    $errChunk = $readAppendedBytes($errFile, $errOffset);
                    if ($errChunk !== '') {
                        $errBuffer .= $errChunk;
                        $flushLiveBuffer($errBuffer, false, $lastLiveOutputAt);
                    }

                    if (!$status['running']) {
                        $exitCode = $status['exitcode'];
                        break;
                    }

                    if (microtime(true) - $lastLiveOutputAt >= 15.0) {
                        $emitLine(sprintf('    | ... laeuft noch (%.0fs)', microtime(true) - $stepStart));
                        $lastLiveOutputAt = microtime(true);
                    }

                    usleep(150_000);
                }

                $closeCode = proc_close($proc);
                if ($exitCode === -1) {
                    $exitCode = $closeCode;
                }

                $outChunk = $readAppendedBytes($outFile, $outOffset);
                if ($outChunk !== '') {
                    $outBuffer .= $outChunk;
                }
                $flushLiveBuffer($outBuffer, true, $lastLiveOutputAt);

                $errChunk = $readAppendedBytes($errFile, $errOffset);
                if ($errChunk !== '') {
                    $errBuffer .= $errChunk;
                }
                $flushLiveBuffer($errBuffer, true, $lastLiveOutputAt);

                $stdout = (string) (@file_get_contents($outFile) ?: '');
                $stderr = (string) (@file_get_contents($errFile) ?: '');
                $raw = trim($stdout.($stdout !== '' && $stderr !== '' ? "\n" : '').$stderr);
            }
        } finally {
            @unlink($outFile);
            @unlink($errFile);
        }

        if ($exitCode !== 0) {
            $stepExitCode = $exitCode;
            if ($raw !== '') {
                $stepOutputParts[] = $raw;
            }
        }
    }

    $duration = microtime(true) - $stepStart;
    $results[] = [
        'label' => $step['label'],
        'exitCode' => $stepExitCode,
        'skipped' => false,
        'duration' => $duration,
        'output' => implode("\n", $stepOutputParts),
    ];

    $status = $stepExitCode === 0 ? '[OK]' : '[FAIL]';
    $emitLine(sprintf('[%d/%d] %-6s %5.1fs  %s', $stepNo, $totalSteps, $status, $duration, $step['label']));
}

$totalDuration = microtime(true) - $totalStart;
$skippedResults = array_values(array_filter($results, static fn (array $r): bool => $r['skipped']));
$executedResults = array_values(array_filter($results, static fn (array $r): bool => !$r['skipped']));
$failedResults = array_values(array_filter($executedResults, static fn (array $r): bool => $r['exitCode'] !== 0));
$passedCount = count($executedResults) - count($failedResults);

$emitLine(sprintf(
    "\n=== FIX SMART SUMMARY (%d/%d OK, %d fehlgeschlagen, %d uebersprungen, %.1fs) ===",
    $passedCount,
    count($executedResults),
    count($failedResults),
    count($skippedResults),
    $totalDuration,
));

if ($failedResults === []) {
    if ($executedResults === []) {
        $emitLine('Keine korrigierbaren Dateien geaendert.');
    } else {
        $emitLine('Alle ausgefuehrten Auto-Fix-Schritte erfolgreich.');
    }
    exit(0);
}

$emitLine('');
foreach ($failedResults as $r) {
    $emitLine(sprintf('--- [FAIL:%d] %s ---', $r['exitCode'], $r['label']));
    $emitLine($compactErrorOutput($r['output'], 30));
    $emitLine('');
}

exit(1);
