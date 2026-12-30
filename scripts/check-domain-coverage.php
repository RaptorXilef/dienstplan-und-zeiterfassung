<?php

declare(strict_types=1);

/**
 * Runs PHPUnit on tests/Unit with PCOV line coverage and computes exact coverage
 * for all Domain-layer files matching src/<Slice>/Domain/.
 *
 * Usage:
 *   php scripts/check-domain-coverage.php [--min=90] [--details]
 */

$projectDir = dirname(__DIR__);
$cloverPath = $projectDir.'/var/log/coverage-domain.xml';
$minCoverage = 90.0;
$showDetails = false;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--min=')) {
        $minCoverage = (float) substr($arg, 6);
    } elseif ($arg === '--details') {
        $showDetails = true;
    }
}

$logDir = dirname($cloverPath);
if (!is_dir($logDir) && !mkdir($logDir, 0775, true) && !is_dir($logDir)) {
    fwrite(STDERR, "Unable to create directory: {$logDir}\n");
    exit(1);
}

$baseEnv = getenv();
$childEnv = is_array($baseEnv) ? $baseEnv : [];
$command = [PHP_BINARY];
$driverLabel = 'PCOV';

if (extension_loaded('pcov')) {
    if (extension_loaded('xdebug')) {
        $command[] = '-d';
        $command[] = 'xdebug.mode=off';
    }
    $command[] = '-d';
    $command[] = 'pcov.enabled=1';
    $command[] = '-d';
    $command[] = 'pcov.directory=src';
    $childEnv['XDEBUG_MODE'] = 'off';
} elseif (extension_loaded('xdebug')) {
    $driverLabel = 'Xdebug fallback';
    $command[] = '-d';
    $command[] = 'xdebug.mode=coverage';
    $childEnv['XDEBUG_MODE'] = 'coverage';
} else {
    fwrite(STDERR, "No code coverage driver loaded (requires pcov or xdebug).\n");
    exit(1);
}

$command[] = $projectDir.'/bin/phpunit';
$command[] = 'tests/Unit';
$command[] = '--coverage-clover='.$cloverPath;

echo sprintf("Running domain coverage via %s...\n", $driverLabel);
$startTime = microtime(true);
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $projectDir, $childEnv);
if (!is_resource($process)) {
    fwrite(STDERR, sprintf("Failed to run PHPUnit with %s.\n", $driverLabel));
    exit(1);
}

$exitCode = proc_close($process);
$elapsedSeconds = microtime(true) - $startTime;
if ($exitCode !== 0) {
    exit($exitCode);
}

if (!is_file($cloverPath)) {
    fwrite(STDERR, "Clover coverage report was not generated at {$cloverPath}.\n");
    exit(1);
}

$xml = simplexml_load_file($cloverPath);
if (!$xml instanceof SimpleXMLElement) {
    fwrite(STDERR, "Failed to parse Clover XML report.\n");
    exit(1);
}

$normalizedProjectPrefix = rtrim(str_replace('\\', '/', $projectDir), '/').'/';
$sliceStats = [];
$fileReports = [];
$totalStatements = 0;
$totalCovered = 0;

$fileNodes = $xml->xpath('//file');
if (is_array($fileNodes)) {
    foreach ($fileNodes as $fileNode) {
        $rawPath = str_replace('\\', '/', (string) ($fileNode['name'] ?? ''));
        $relativePath = str_starts_with($rawPath, $normalizedProjectPrefix)
            ? substr($rawPath, strlen($normalizedProjectPrefix))
            : $rawPath;

        if (!preg_match('#^src/([^/]+)/Domain/#', $relativePath, $matches)) {
            continue;
        }

        $slice = $matches[1];
        $metrics = $fileNode->metrics;
        $statements = (int) ($metrics['statements'] ?? 0);
        $covered = (int) ($metrics['coveredstatements'] ?? 0);

        $totalStatements += $statements;
        $totalCovered += $covered;

        if (!isset($sliceStats[$slice])) {
            $sliceStats[$slice] = ['statements' => 0, 'covered' => 0, 'files' => 0];
        }
        $sliceStats[$slice]['statements'] += $statements;
        $sliceStats[$slice]['covered'] += $covered;
        ++$sliceStats[$slice]['files'];

        $uncoveredLines = [];
        foreach ($fileNode->line as $lineNode) {
            if ((string) ($lineNode['type'] ?? '') === 'stmt' && (int) ($lineNode['count'] ?? 0) === 0) {
                $uncoveredLines[] = (int) ($lineNode['num'] ?? 0);
            }
        }

        $fileReports[] = [
            'path' => $relativePath,
            'statements' => $statements,
            'covered' => $covered,
            'missed' => $statements - $covered,
            'percent' => $statements > 0 ? ($covered / $statements) * 100.0 : 100.0,
            'uncoveredLines' => $uncoveredLines,
        ];
    }
}

ksort($sliceStats);
usort($fileReports, static fn (array $a, array $b): int => $b['missed'] <=> $a['missed'] ?: $a['path'] <=> $b['path']);

$overallPercent = $totalStatements > 0 ? ($totalCovered / $totalStatements) * 100.0 : 100.0;

echo "\n=== Domain-Layer Line Coverage (src/*/Domain/) ===\n";
foreach ($sliceStats as $slice => $stats) {
    $pct = $stats['statements'] > 0 ? ($stats['covered'] / $stats['statements']) * 100.0 : 100.0;
    printf("  %-18s %5d / %-5d (%6.2f%%) [%d files]\n", $slice, $stats['covered'], $stats['statements'], $pct, $stats['files']);
}
echo str_repeat('-', 58)."\n";
printf("  %-18s %5d / %-5d (%6.2f%%)\n", 'TOTAL DOMAIN', $totalCovered, $totalStatements, $overallPercent);

if ($showDetails) {
    echo "\nTop uncovered Domain files:\n";
    $shown = 0;
    foreach ($fileReports as $report) {
        if ($report['missed'] === 0) {
            continue;
        }
        $lineSample = implode(',', array_slice($report['uncoveredLines'], 0, 15));
        if (count($report['uncoveredLines']) > 15) {
            $lineSample .= ',...';
        }
        printf("  %4d missed (%5.1f%%)  %s  [%s]\n", $report['missed'], $report['percent'], $report['path'], $lineSample);
        if (++$shown >= 35) {
            break;
        }
    }
}

if ($overallPercent + 0.0001 < $minCoverage) {
    fwrite(STDERR, sprintf("\n[FAIL] Domain coverage %.2f%% is below required threshold %.2f%%.\n", $overallPercent, $minCoverage));
    exit(1);
}

echo sprintf("\n[OK] Domain coverage %.2f%% meets target >= %.2f%% (%.1fs, %s).\n", $overallPercent, $minCoverage, $elapsedSeconds, $driverLabel);
exit(0);
