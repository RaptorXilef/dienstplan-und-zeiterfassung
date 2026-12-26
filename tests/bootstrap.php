<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

$hasExternalDatabaseUrl = false;
foreach ([$_SERVER['DATABASE_URL'] ?? null, $_ENV['DATABASE_URL'] ?? null, getenv('DATABASE_URL')] as $databaseUrlCandidate) {
    if (is_string($databaseUrlCandidate) && trim($databaseUrlCandidate) !== '') {
        $hasExternalDatabaseUrl = true;
        break;
    }
}

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

// Isolate SQLite test databases per PHP worker process at runtime (never baked into var/cache/test).
// Preserves any externally provided DATABASE_URL (e.g. MariaDB parity tests via `composer test-mariadb`).
(static function (string $projectDir, bool $preserveExternalDatabaseUrl): void {
    if ($preserveExternalDatabaseUrl) {
        return;
    }

    $configuredUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
    if (!is_string($configuredUrl)) {
        return;
    }

    $trimmedUrl = trim($configuredUrl);
    if (
        (!str_starts_with($trimmedUrl, 'sqlite://') && !str_starts_with($trimmedUrl, 'sqlite3://'))
        || str_contains($trimmedUrl, ':memory:')
    ) {
        return;
    }

    $resolveToken = static function (string $name): string {
        foreach ([$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)] as $candidate) {
            if (!is_string($candidate) && !is_int($candidate)) {
                continue;
            }

            $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string) $candidate));
            if (is_string($sanitized) && $sanitized !== '') {
                return $sanitized;
            }
        }

        return '';
    };

    $uniqueToken = $resolveToken('UNIQUE_TEST_TOKEN');
    $testToken = $resolveToken('TEST_TOKEN');
    $pid = getmypid();
    $pidSuffix = $pid !== false ? (string) $pid : bin2hex(random_bytes(4));

    $workerKey = $uniqueToken !== ''
        ? sprintf('w%s_p%s', $uniqueToken, $pidSuffix)
        : sprintf('w%s_p%s', $testToken !== '' ? $testToken : 'single', $pidSuffix);

    $dbDir = $projectDir.'/var/cache/test_db';
    if (!is_dir($dbDir) && !@mkdir($dbDir, 0775, true) && !is_dir($dbDir)) {
        throw new RuntimeException(sprintf('Unable to create isolated SQLite test directory "%s".', $dbDir));
    }

    $dbPath = $dbDir.'/data_test_'.$workerKey.'.db';
    $normalizedPath = str_replace('\\', '/', $dbPath);
    $isolatedDatabaseUrl = str_starts_with($normalizedPath, '/')
        ? 'sqlite:///'.$normalizedPath
        : 'sqlite:///'.ltrim($normalizedPath, '/');

    $_SERVER['DATABASE_URL'] = $isolatedDatabaseUrl;
    $_ENV['DATABASE_URL'] = $isolatedDatabaseUrl;
    putenv('DATABASE_URL='.$isolatedDatabaseUrl);

    register_shutdown_function(static function () use ($dbDir, $dbPath): void {
        foreach ([$dbPath, $dbPath.'-wal', $dbPath.'-shm', $dbPath.'-journal'] as $artifact) {
            if (is_file($artifact)) {
                @unlink($artifact);
            }
        }

        $staleThreshold = time() - 3600;
        $staleCandidates = glob($dbDir.'/data_test_*.db*');
        if (!is_array($staleCandidates)) {
            return;
        }

        foreach ($staleCandidates as $staleFile) {
            if (!is_file($staleFile)) {
                continue;
            }

            $modifiedAt = @filemtime($staleFile);
            if ($modifiedAt !== false && $modifiedAt < $staleThreshold) {
                @unlink($staleFile);
            }
        }
    });
})(dirname(__DIR__), $hasExternalDatabaseUrl);

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}
