<?php

declare(strict_types=1);

set_time_limit(0);
ob_implicit_flush(true);

$root = dirname(__DIR__);
chdir($root);

$args = array_slice($argv, 1);
$onlyFrontend = in_array('--only=frontend', $args, true);
$onlyBackend = in_array('--only=backend', $args, true);
$fast = in_array('--fast', $args, true);
$withAudit = in_array('--audit', $args, true);
$ciMode = in_array('--ci', $args, true);

if (in_array('--help', $args, true)) {
    echo "Verwendung: php scripts/check-all.php [--only=frontend|backend] [--fast] [--audit] [--ci]\n";
    exit(0);
}

$runFrontend = !$onlyBackend;
$runBackend = !$onlyFrontend;

$resolveParatestProcesses = static function (bool $isCiMode): int {
    $override = getenv('PARATEST_PROCESSES');
    if (is_string($override)) {
        $trimmed = trim($override);
        if ($trimmed !== '' && ctype_digit($trimmed) && (int) $trimmed >= 1) {
            return (int) $trimmed;
        }
    }

    if ($isCiMode) {
        return 4;
    }

    $cores = 0;
    $winCores = getenv('NUMBER_OF_PROCESSORS');
    if (is_string($winCores) && ctype_digit(trim($winCores))) {
        $cores = (int) trim($winCores);
    } elseif (is_readable('/proc/cpuinfo')) {
        $cpuinfo = @file_get_contents('/proc/cpuinfo');
        if (is_string($cpuinfo)) {
            $matches = [];
            $cores = (int) preg_match_all('/^processor\s*:/m', $cpuinfo, $matches);
        }
    }

    if ($cores < 1) {
        $cores = 8;
    }

    return min(16, max(4, intdiv($cores, 2)));
};

$paratestProcesses = $resolveParatestProcesses($ciMode);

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
 * @var list<array{name: string, cmd: string}> $steps
 */
$steps = [];

// -------------------------------------------------------------------------
// 1. FRONTEND (JS, TS, CSS, JSON, Vite-Build vor ParaTest fuer manifest.json)
// -------------------------------------------------------------------------
if ($runFrontend) {
    $steps[] = [
        'name' => 'Biome (JS/TS/CSS/JSON)',
        'cmd' => 'npx biome check --error-on-warnings --colors=off .',
    ];
    if (is_file($root.'/scripts/check-css-tokens.php')) {
        $steps[] = [
            'name' => 'CSS Token Guardrails',
            'cmd' => $php.' scripts/check-css-tokens.php',
        ];
    }
    $steps[] = [
        'name' => 'TypeScript (tsc --noEmit)',
        'cmd' => 'npm run typecheck',
    ];
    $steps[] = [
        'name' => 'TypeScript Unit Tests (node --test)',
        'cmd' => 'npm run test:unit',
    ];
    if (is_file($root.'/node_modules/.bin/stylelint') || is_file($root.'/node_modules/.bin/stylelint.cmd')) {
        $steps[] = [
            'name' => 'Stylelint (CSS)',
            'cmd' => 'npx stylelint "assets/**/*.css" --no-color',
        ];
    }
    $steps[] = [
        'name' => 'Knip (Unused Code/Deps)',
        'cmd' => 'npm run chk:unused',
    ];
    if (!$fast && (is_file($root.'/node_modules/.bin/vitest') || is_file($root.'/node_modules/.bin/vitest.cmd'))) {
        $steps[] = [
            'name' => 'Vitest (Frontend-Tests)',
            'cmd' => 'npx vitest run',
        ];
    }
    if (!$fast) {
        $steps[] = [
            'name' => 'Vite Build (Prod-Bundle & Manifest)',
            'cmd' => 'npm run build',
        ];
    }
    if ($withAudit) {
        $steps[] = [
            'name' => 'npm audit',
            'cmd' => 'npm audit --audit-level=moderate',
        ];
    }
}

// -------------------------------------------------------------------------
// 2. BACKEND (Composer, PHP, Symfony, Doctrine, Twig, YAML, .htaccess, Tests)
// -------------------------------------------------------------------------
if ($runBackend) {
    $steps[] = [
        'name' => 'Composer validate',
        'cmd' => 'composer validate --strict --no-interaction',
    ];
    if (is_file($root.'/composer-dependency-analyser.php') && is_file($root.'/vendor/bin/composer-dependency-analyser')) {
        $steps[] = [
            'name' => 'Composer Dependency Analyser',
            'cmd' => $php.' vendor/bin/composer-dependency-analyser --config=composer-dependency-analyser.php',
        ];
    }
    if (is_file($root.'/vendor/bin/parallel-lint')) {
        $lintPaths = array_filter(
            ['src', 'tests', 'config', 'migrations', 'public/index.php', 'scripts'],
            static fn (string $p): bool => file_exists($root.'/'.$p),
        );
        $steps[] = [
            'name' => 'PHP Parallel Lint (Syntax)',
            'cmd' => $php.' vendor/bin/parallel-lint --no-progress --no-colors '.implode(' ', $lintPaths),
        ];
    }
    if (is_file($root.'/scripts/check-htaccess.php')) {
        $steps[] = [
            'name' => 'Apache .htaccess (Statisch)',
            'cmd' => $php.' scripts/check-htaccess.php',
        ];
    }

    $yamlTargets = array_filter(
        ['config', 'deptrac.yaml', 'compose.yaml', 'compose.override.yaml'],
        static fn (string $p): bool => file_exists($root.'/'.$p),
    );
    if ($yamlTargets !== []) {
        $steps[] = [
            'name' => 'Symfony lint:yaml',
            'cmd' => $php.' bin/console lint:yaml '.implode(' ', $yamlTargets).' --parse-tags --no-ansi --no-interaction',
        ];
    }
    $steps[] = [
        'name' => 'Symfony lint:twig',
        'cmd' => $php.' bin/console lint:twig templates --show-deprecations --no-ansi --no-interaction',
    ];
    if (is_dir($root.'/translations')) {
        $steps[] = [
            'name' => 'Symfony lint:xliff',
            'cmd' => $php.' bin/console lint:xliff translations --no-ansi --no-interaction',
        ];
    }
    $steps[] = [
        'name' => 'Symfony lint:container',
        'cmd' => $php.' bin/console lint:container --no-ansi --no-interaction',
    ];
    $steps[] = [
        'name' => 'Doctrine schema:validate (--skip-sync)',
        'cmd' => $php.' bin/console doctrine:schema:validate --skip-sync --no-ansi --no-interaction',
    ];
    if (is_file($root.'/vendor/bin/twig-cs-fixer')) {
        $steps[] = [
            'name' => 'Twig CS Fixer',
            'cmd' => $php.' vendor/bin/twig-cs-fixer lint templates --no-ansi',
        ];
    }
    $steps[] = [
        'name' => 'PHPStan',
        'cmd' => $php.' vendor/bin/phpstan analyse --no-progress --no-interaction --error-format=raw --memory-limit=1G',
    ];
    if (is_file($root.'/deptrac.yaml')) {
        $steps[] = [
            'name' => 'Deptrac (VSA/DDD-Grenzen)',
            'cmd' => $php.' vendor/bin/deptrac analyse --config-file=deptrac.yaml --no-progress --no-ansi --no-interaction',
        ];
    }
    $steps[] = [
        'name' => 'PHP-CS-Fixer (--dry-run)',
        'cmd' => $php.' vendor/bin/php-cs-fixer fix --dry-run --diff --show-progress=none --no-ansi --no-interaction',
    ];
    $steps[] = [
        'name' => 'Rector (--dry-run)',
        'cmd' => $php.' vendor/bin/rector process --dry-run --no-progress-bar --no-ansi',
    ];
    if (!$fast) {
        $steps[] = [
            'name' => sprintf('ParaTest (PHPUnit, %d Prozesse)', $paratestProcesses),
            'cmd' => sprintf('%s bin/paratest --processes=%d --no-coverage --colors=never --no-progress', $php, $paratestProcesses),
        ];
    }
    if ($withAudit) {
        $steps[] = [
            'name' => 'Composer audit',
            'cmd' => 'composer audit --no-interaction',
        ];
    }
}

$baseEnv = getenv();
if (!is_array($baseEnv)) {
    $baseEnv = [];
}
$env = array_merge($baseEnv, [
    'XDEBUG_MODE' => 'off',
    'NO_COLOR' => '1',
    'CI' => 'true',
    'COMPOSER_NO_INTERACTION' => '1',
    'COMPOSER_PROCESS_TIMEOUT' => '0',
]);
// Kein FORCE_COLOR neben NO_COLOR setzen (vermeidet Node-Warnung bei Biome/TS/Vite).
unset($env['FORCE_COLOR']);

$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$maxLinesPerFailure = 200;
$totalSteps = count($steps);

/** @var list<array{name: string, cmd: string, exitCode: int, duration: float, output: string}> $results */
$results = [];
$totalStart = microtime(true);

$emitLine(sprintf('=== CHECK RUN (%d Schritte) ===', $totalSteps));

foreach ($steps as $index => $step) {
    $stepNo = $index + 1;
    $outFile = tempnam(sys_get_temp_dir(), 'chk_out_');
    $errFile = tempnam(sys_get_temp_dir(), 'chk_err_');

    if ($outFile === false || $errFile === false) {
        if ($outFile !== false) {
            @unlink($outFile);
        }
        if ($errFile !== false) {
            @unlink($errFile);
        }

        $result = [
            'name' => $step['name'],
            'cmd' => $step['cmd'],
            'exitCode' => 1,
            'duration' => 0.0,
            'output' => 'Konnte keine temporaere Ausgabedatei erstellen.',
        ];
        $results[] = $result;
        $emitLine(sprintf('[%2d/%2d] %-9s %5.1fs  %s', $stepNo, $totalSteps, '[FAIL:1]', 0.0, $step['name']));
        continue;
    }

    $descriptors = [
        0 => ['file', $nullDevice, 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];

    $start = microtime(true);
    try {
        $proc = proc_open($step['cmd'], $descriptors, $pipes, $root, $env);
        if (!is_resource($proc)) {
            $exitCode = 127;
            $raw = 'proc_open fehlgeschlagen fuer: '.$step['cmd'];
        } else {
            $exitCode = proc_close($proc);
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
        'name' => $step['name'],
        'cmd' => $step['cmd'],
        'exitCode' => $exitCode,
        'duration' => $duration,
        'output' => trim($clean),
    ];

    $status = $exitCode === 0 ? '[OK]  ' : sprintf('[FAIL:%d]', $exitCode);
    $emitLine(sprintf('[%2d/%2d] %-9s %5.1fs  %s', $stepNo, $totalSteps, $status, $duration, $step['name']));
}

$totalDuration = microtime(true) - $totalStart;
$failed = array_values(array_filter($results, static fn (array $r): bool => $r['exitCode'] !== 0));

// Vollstaendiges Log wegschreiben (fuer grosse Ausgaben)
$logDir = $root.'/var/log';
$logFile = $logDir.'/check-all.log';
if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
    $logLines = ['Check-Lauf: '.date('c').' ('.sprintf('%.1fs', $totalDuration).")\n"];
    foreach ($results as $r) {
        $status = $r['exitCode'] === 0 ? 'OK' : 'FAIL('.$r['exitCode'].')';
        $logLines[] = sprintf(
            "=== [%s] %s (%.1fs) (%s) ===\n%s\n",
            $status,
            $r['name'],
            $r['duration'],
            $r['cmd'],
            $r['output'] !== '' ? $r['output'] : '(keine Ausgabe)',
        );
    }
    @file_put_contents($logFile, implode("\n", $logLines));
}

$emitLine(sprintf(
    "\n=== CHECK SUMMARY (%d/%d OK, %d fehlgeschlagen, %.1fs) ===",
    count($results) - count($failed),
    count($results),
    count($failed),
    $totalDuration,
));

if ($failed === []) {
    $emitLine('Alle Pruefungen erfolgreich.');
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
        $emitLine("... ({$omitted} weitere Zeilen gekuerzt - komplettes Log in var/log/check-all.log)");
    } else {
        $emitLine($r['output']);
    }
}

exit(1);
