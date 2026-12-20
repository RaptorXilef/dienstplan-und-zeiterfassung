<?php

declare(strict_types=1);

set_time_limit(0);

$root = dirname(__DIR__);
chdir($root);

$args = array_slice($argv, 1);
$onlyFrontend = in_array('--only=frontend', $args, true);
$onlyBackend = in_array('--only=backend', $args, true);
$fast = in_array('--fast', $args, true);
$withAudit = in_array('--audit', $args, true);

if (in_array('--help', $args, true)) {
    echo "Verwendung: php scripts/check-all.php [--only=frontend|backend] [--fast] [--audit]\n";
    exit(0);
}

$runFrontend = !$onlyBackend;
$runBackend = !$onlyFrontend;

$php = escapeshellarg(PHP_BINARY);

/**
 * @var list<array{name: string, cmd: string}> $steps
 */
$steps = [];

// -------------------------------------------------------------------------
// 1. FRONTEND (JS, TS, CSS, JSON, Vite-Build vor ParaTest für manifest.json)
// -------------------------------------------------------------------------
if ($runFrontend) {
    $steps[] = [
        'name' => 'Biome (JS/TS/CSS/JSON)',
        'cmd' => 'npx biome check --colors=off .',
    ];
    $steps[] = [
        'name' => 'TypeScript (tsc --noEmit)',
        'cmd' => 'npx tsc --noEmit --pretty false',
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
        'cmd' => $php.' vendor/bin/phpstan analyse src tests --no-progress --no-interaction --error-format=raw --memory-limit=1G',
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
            'name' => 'ParaTest (PHPUnit)',
            'cmd' => $php.' bin/paratest --processes=4 --no-coverage --colors=never',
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
    'FORCE_COLOR' => '0',
    'CI' => 'true',
    'COMPOSER_NO_INTERACTION' => '1',
]);

$nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$maxLinesPerFailure = 200;

/** @var list<array{name: string, cmd: string, exitCode: int, duration: float, output: string}> $results */
$results = [];
$totalStart = microtime(true);

foreach ($steps as $step) {
    $outFile = tempnam(sys_get_temp_dir(), 'chk_out_');
    $errFile = tempnam(sys_get_temp_dir(), 'chk_err_');

    if ($outFile === false || $errFile === false) {
        $results[] = [
            'name' => $step['name'],
            'cmd' => $step['cmd'],
            'exitCode' => 1,
            'duration' => 0.0,
            'output' => 'Konnte keine temporäre Ausgabedatei erstellen.',
        ];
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
            $raw = 'proc_open fehlgeschlagen für: '.$step['cmd'];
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

    $clean = preg_replace('/\x1B\[[0-9;?]*[ -\/]*[@-~]/', '', $raw) ?? $raw;
    $results[] = [
        'name' => $step['name'],
        'cmd' => $step['cmd'],
        'exitCode' => $exitCode,
        'duration' => microtime(true) - $start,
        'output' => trim($clean),
    ];
}

$totalDuration = microtime(true) - $totalStart;
$failed = array_values(array_filter($results, static fn (array $r): bool => $r['exitCode'] !== 0));

// Vollständiges Log wegschreiben (für riesige Ausgaben)
$logDir = $root.'/var/log';
$logFile = $logDir.'/check-all.log';
if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
    $logLines = ['Check-Lauf: '.date('c').' ('.sprintf('%.1fs', $totalDuration).")\n"];
    foreach ($results as $r) {
        $status = $r['exitCode'] === 0 ? 'OK' : 'FAIL('.$r['exitCode'].')';
        $logLines[] = "=== [{$status}] {$r['name']} ({$r['cmd']}) ===\n".($r['output'] ?: '(keine Ausgabe)')."\n";
    }
    @file_put_contents($logFile, implode("\n", $logLines));
}

// Kompakte Übersicht für Antigravity
echo sprintf(
    "=== CHECK SUMMARY (%d/%d OK, %d fehlgeschlagen, %.1fs) ===\n",
    count($results) - count($failed),
    count($results),
    count($failed),
    $totalDuration,
);

foreach ($results as $r) {
    $status = $r['exitCode'] === 0 ? '[OK]  ' : sprintf('[FAIL:%d]', $r['exitCode']);
    echo sprintf("%-9s %5.1fs  %s\n", $status, $r['duration'], $r['name']);
}

if ($failed === []) {
    echo "\nAlle Prüfungen erfolgreich.\n";
    exit(0);
}

echo "\n=== FEHLERDETAILS ===\n";
foreach ($failed as $r) {
    echo "\n--- {$r['name']} (Exit {$r['exitCode']}) | {$r['cmd']} ---\n";
    if ($r['output'] === '') {
        echo "(keine Ausgabe)\n";
        continue;
    }
    $lines = preg_split('/\R/', $r['output']) ?: [$r['output']];
    if (count($lines) > $maxLinesPerFailure) {
        $omitted = count($lines) - $maxLinesPerFailure;
        echo implode("\n", array_slice($lines, 0, $maxLinesPerFailure))."\n";
        echo "... ({$omitted} weitere Zeilen gekürzt - komplettes Log in var/log/check-all.log)\n";
    } else {
        echo $r['output']."\n";
    }
}

exit(1);
