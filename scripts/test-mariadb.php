<?php

declare(strict_types=1);

/**
 * Fail-Closed MariaDB-Paritaetstest-Runner (`composer test-mariadb`).
 *
 * Prueft echte MariaDB/MySQL-Kompatibilitaet fuer Migrationen, Doctrine-Schema-Sync
 * und die kuratierte Paritaets-Testsuite, ohne SQLite als Standard-Testtreiber anzutasten.
 *
 * Sicherheits-Guard (Fail-Closed, vor jeder Datenbankverbindung):
 * - Schema zwingend `mysql` oder `mariadb`
 * - Host zwingend `127.0.0.1` oder `localhost`
 * - Datenbankname zwingend alphanumerisch/Unterstrich und MUSS auf `_tests` enden
 * - Zweite Pruefung via `SELECT DATABASE()` vor jedem DROP TABLE
 */

use Symfony\Component\Dotenv\Dotenv;

set_time_limit(0);
ob_implicit_flush(true);

$root = dirname(__DIR__);
chdir($root);

/**
 * Ermittelt zusaetzliche `-d extension=...`-Flags, falls benoetigte Extensions
 * im lokalen CLI-PHP nicht vorab geladen sind (z. B. XAMPP unter Windows).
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

// Falls pdo_mysql in diesem Prozess nicht geladen ist, einmalig sauber mit -d extension=pdo_mysql neu starten
if (!extension_loaded('pdo_mysql')) {
    $alreadyReexec = getenv('TEST_MARIADB_REEXEC') === '1';
    $mysqlExtArgs = $resolveExtensionArgs(['pdo_mysql']);

    if (!$alreadyReexec && $mysqlExtArgs !== []) {
        $reexecCmd = array_merge([PHP_BINARY], $mysqlExtArgs, [__FILE__], array_slice($argv, 1));
        $baseEnv = getenv();
        $reexecEnv = is_array($baseEnv) ? $baseEnv : [];
        $reexecEnv['TEST_MARIADB_REEXEC'] = '1';

        $proc = proc_open($reexecCmd, [STDIN, STDOUT, STDERR], $pipes, $root, $reexecEnv);
        if (!is_resource($proc)) {
            fwrite(STDERR, "[ERROR] Konnte PHP-Prozess mit pdo_mysql nicht starten.\n");
            exit(1);
        }

        exit(proc_close($proc));
    }

    fwrite(STDERR, "[ERROR] Die PHP-Extension 'pdo_mysql' ist nicht geladen oder nicht verfuegbar.\n");
    fwrite(STDERR, "Bitte aktiviere extension=pdo_mysql in der CLI-php.ini.\n");
    exit(1);
}

$autoload = $root.'/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "[ERROR] vendor/autoload.php nicht gefunden. Bitte zuerst `composer install` ausfuehren.\n");
    exit(1);
}
require $autoload;

/**
 * Liest MARIADB_TEST_DATABASE_URL aus Prozess-Umgebung oder `.env.test.local`.
 */
$resolveDatabaseUrl = static function (string $projectRoot): ?string {
    $candidates = [
        getenv('MARIADB_TEST_DATABASE_URL'),
        $_SERVER['MARIADB_TEST_DATABASE_URL'] ?? null,
        $_ENV['MARIADB_TEST_DATABASE_URL'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            return trim($candidate);
        }
    }

    $envTestLocal = $projectRoot.'/.env.test.local';
    if (is_file($envTestLocal)) {
        $raw = file_get_contents($envTestLocal);
        if (is_string($raw) && trim($raw) !== '') {
            $parsed = (new Dotenv())->parse($raw, $envTestLocal);
            if (isset($parsed['MARIADB_TEST_DATABASE_URL']) && trim($parsed['MARIADB_TEST_DATABASE_URL']) !== '') {
                return trim($parsed['MARIADB_TEST_DATABASE_URL']);
            }
        }
    }

    return null;
};

$databaseUrl = $resolveDatabaseUrl($root);
if ($databaseUrl === null) {
    fwrite(STDERR, "[ABORT] MARIADB_TEST_DATABASE_URL ist nicht konfiguriert.\n\n");
    fwrite(STDERR, "Fuer lokale MariaDB-Paritaetstests bitte eine gitignorierte Datei `.env.test.local` im Projektstamm anlegen\n");
    fwrite(STDERR, "(Vorlage: `.env.test.local.example`) mit folgendem Inhalt:\n\n");
    fwrite(STDERR, "  MARIADB_TEST_DATABASE_URL=\"mysql://root:@127.0.0.1:3306/dienstplan_zeiterfassung_tests?serverVersion=10.4.32-MariaDB&charset=utf8mb4\"\n\n");
    fwrite(STDERR, "Danach erneut `composer test-mariadb` ausfuehren.\n");
    exit(1);
}

// -------------------------------------------------------------------------
// 1. HARTER FAIL-CLOSED SICHERHEITS-GUARD (VOR JEDER DB-VERBINDUNG)
// -------------------------------------------------------------------------
$parts = parse_url($databaseUrl);
if (!is_array($parts)) {
    fwrite(STDERR, "[ABORT] Sicherheits-Guard: MARIADB_TEST_DATABASE_URL ist keine gueltige URL.\n");
    exit(1);
}

$scheme = strtolower((string) ($parts['scheme'] ?? ''));
if (!in_array($scheme, ['mysql', 'mariadb'], true)) {
    fwrite(STDERR, sprintf("[ABORT] Sicherheits-Guard: Schema '%s' nicht erlaubt (nur 'mysql' oder 'mariadb').\n", $scheme));
    exit(1);
}

$host = strtolower((string) ($parts['host'] ?? ''));
if (!in_array($host, ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, sprintf("[ABORT] Sicherheits-Guard: Host '%s' abgelehnt (nur '127.0.0.1' oder 'localhost' erlaubt).\n", $host));
    exit(1);
}

$rawPath = ltrim((string) ($parts['path'] ?? ''), '/');
if (
    $rawPath === ''
    || str_contains($rawPath, '/')
    || preg_match('/^[a-zA-Z0-9_]+$/', $rawPath) !== 1
    || !str_ends_with($rawPath, '_tests')
    || $rawPath === '_tests'
) {
    fwrite(STDERR, sprintf(
        "[ABORT] Sicherheits-Guard: Datenbankname '%s' abgelehnt (muss alphanumerisch/Unterstrich sein und zwingend auf '_tests' enden, z. B. 'dienstplan_zeiterfassung_tests').\n",
        $rawPath,
    ));
    exit(1);
}

$dbName = $rawPath;
$port = isset($parts['port']) ? (int) $parts['port'] : 3306;
$user = isset($parts['user']) ? rawurldecode((string) $parts['user']) : '';
$pass = isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : '';

echo sprintf("=== MariaDB Parity Runner ===\nZiel: %s://%s:%d/%s (Fail-Closed Guard OK)\n\n", $scheme, $host, $port, $dbName);

// -------------------------------------------------------------------------
// 2. DEDIZIERTE TEST-DATENBANK ANLEGEN & AUSSCHLIESSLICH DEREN TABELLEN LEEREN
// -------------------------------------------------------------------------
$pdoOptions = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];

try {
    $serverDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
    $pdoServer = new PDO($serverDsn, $user, $pass, $pdoOptions);
    $pdoServer->exec(sprintf(
        'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        $dbName,
    ));
    $pdoServer->exec(sprintf(
        'ALTER DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        $dbName,
    ));
    $pdoServer = null;

    $dbDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $dbName);
    $pdoDb = new PDO($dbDsn, $user, $pass, $pdoOptions);

    // Zweiter Fail-Closed-Guard: Aktive Datenbank vor jedem DROP verifizieren
    $activeDb = $pdoDb->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($activeDb) || $activeDb !== $dbName) {
        fwrite(STDERR, sprintf(
            "[ABORT] Sicherheits-Guard: Aktive Datenbank '%s' stimmt nicht mit Ziel '%s' ueberein.\n",
            is_scalar($activeDb) ? (string) $activeDb : 'null',
            $dbName,
        ));
        exit(1);
    }

    $pdoDb->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $viewsStmt = $pdoDb->query("SHOW FULL TABLES WHERE Table_type = 'VIEW'");
        $views = $viewsStmt !== false ? $viewsStmt->fetchAll(PDO::FETCH_NUM) : [];
        foreach ($views as $row) {
            $viewName = str_replace('`', '``', (string) $row[0]);
            $pdoDb->exec(sprintf('DROP VIEW IF EXISTS `%s`', $viewName));
        }

        $tablesStmt = $pdoDb->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        $tables = $tablesStmt !== false ? $tablesStmt->fetchAll(PDO::FETCH_NUM) : [];
        foreach ($tables as $row) {
            $tableName = str_replace('`', '``', (string) $row[0]);
            $pdoDb->exec(sprintf('DROP TABLE IF EXISTS `%s`', $tableName));
        }
    } finally {
        $pdoDb->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
    $pdoDb = null;

    echo sprintf("[OK] Test-Datenbank '%s' bereit und geleert.\n\n", $dbName);
} catch (PDOException $e) {
    fwrite(STDERR, sprintf("[ERROR] MariaDB-Verbindung/Reset fehlgeschlagen: %s\n", $e->getMessage()));
    fwrite(STDERR, "Bitte sicherstellen, dass der lokale MariaDB/MySQL-Dienst laeuft und die Zugangsdaten in `.env.test.local` stimmen.\n");
    exit(1);
}

// -------------------------------------------------------------------------
// 3. MIGRATIONEN, SCHEMA-SYNC & KURATIERTE PARITAETS-SMOKE-SUITE AUSFUEHREN
// -------------------------------------------------------------------------
$baseEnv = getenv();
$childEnv = array_merge(is_array($baseEnv) ? $baseEnv : [], [
    'APP_ENV' => 'test',
    'APP_DEBUG' => '1',
    'DATABASE_URL' => $databaseUrl,
    'DOCTRINE_TEST_DBNAME_SUFFIX' => '',
    'XDEBUG_MODE' => 'off',
    'NO_COLOR' => '1',
]);
unset($childEnv['FORCE_COLOR']);

$childPerfArgs = [];
if (extension_loaded('xdebug')) {
    $childPerfArgs[] = '-d';
    $childPerfArgs[] = 'xdebug.mode=off';
}
if (extension_loaded('pcov')) {
    $childPerfArgs[] = '-d';
    $childPerfArgs[] = 'pcov.enabled=0';
}

$childExtArgs = $resolveExtensionArgs(['pdo_mysql', 'pdo_sqlite', 'zip', 'gd']);

$smokeTests = [
    'tests/Functional/MigrationsSchemaSyncTest.php',
    'tests/Functional/SelectiveDatabaseFieldEncryptionWorkflowTest.php',
    'tests/Functional/Security/IdleTimeoutWorkflowTest.php',
    'tests/Functional/ShiftPlanning/ScheduleWorkflowTest.php',
    'tests/Functional/TimeTrackingWorkflowTest.php',
];

/** @var list<array{name: string, cmd: list<string>}> $steps */
$steps = [
    [
        'name' => 'Doctrine Migrations (MariaDB)',
        'cmd' => array_merge([PHP_BINARY], $childPerfArgs, $childExtArgs, ['bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--no-ansi']),
    ],
    [
        'name' => 'Doctrine Schema Validate (Full DB Sync)',
        'cmd' => array_merge([PHP_BINARY], $childPerfArgs, $childExtArgs, ['bin/console', 'doctrine:schema:validate', '--no-ansi']),
    ],
    [
        'name' => 'MariaDB Parity Smoke Suite (PHPUnit)',
        'cmd' => array_merge([PHP_BINARY], $childPerfArgs, $childExtArgs, ['vendor/bin/phpunit', '--no-coverage', '--colors=never'], $smokeTests),
    ],
];

foreach ($steps as $index => $step) {
    $stepNo = $index + 1;
    echo sprintf("--- [%d/%d] %s ---\n", $stepNo, count($steps), $step['name']);

    $proc = proc_open($step['cmd'], [STDIN, STDOUT, STDERR], $pipes, $root, $childEnv);
    if (!is_resource($proc)) {
        fwrite(STDERR, sprintf("[ERROR] Schritt '%s' konnte nicht gestartet werden.\n", $step['name']));
        exit(1);
    }

    $exitCode = proc_close($proc);
    if ($exitCode !== 0) {
        fwrite(STDERR, sprintf("\n[FAIL] Schritt '%s' fehlgeschlagen (Exit-Code %d).\n", $step['name'], $exitCode));
        exit($exitCode);
    }

    echo "\n";
}

echo sprintf("=== MariaDB Parity Runner: %d/%d Schritte OK ===\n", count($steps), count($steps));
exit(0);
