<?php

declare(strict_types=1);

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\CreateFacility\CreateFacilityCommand;
use App\Facility\Application\CreateFacility\CreateFacilityHandler;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Kernel;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\Dotenv\Dotenv;

set_time_limit(0);

$projectRoot = dirname(__DIR__);
chdir($projectRoot);

$manifestPath = $projectRoot.'/public/build/.vite/manifest.json';
$entrypointsPath = $projectRoot.'/public/build/.vite/entrypoints.json';
if (!is_file($manifestPath) || !is_file($entrypointsPath)) {
    fwrite(STDERR, "[E2E ERROR] public/build/.vite/manifest.json oder entrypoints.json fehlt. Bitte zuerst `npm run build` ausfuehren.\n");
    exit(1);
}

$autoloadPath = $projectRoot.'/vendor/autoload.php';
if (!is_file($autoloadPath)) {
    fwrite(STDERR, "[E2E ERROR] vendor/autoload.php fehlt. Bitte zuerst `composer install` ausfuehren.\n");
    exit(1);
}

$e2eDir = $projectRoot.'/var/e2e';
if (!is_dir($e2eDir) && !mkdir($e2eDir, 0775, true) && !is_dir($e2eDir)) {
    fwrite(STDERR, "[E2E ERROR] Konnte Verzeichnis var/e2e nicht erstellen.\n");
    exit(1);
}

$dbPath = $e2eDir.'/e2e.sqlite';
foreach ([$dbPath, $dbPath.'-wal', $dbPath.'-shm', $e2eDir.'/fixture.json'] as $staleFile) {
    if (is_file($staleFile) && !@unlink($staleFile)) {
        fwrite(STDERR, sprintf("[E2E ERROR] Konnte alte Datei nicht entfernen: %s\n", $staleFile));
        exit(1);
    }
}

$sessionsDir = $projectRoot.'/var/cache/test/sessions';
if (is_dir($sessionsDir)) {
    $sessionFiles = glob($sessionsDir.'/*') ?: [];
    foreach ($sessionFiles as $sessionFile) {
        if (is_file($sessionFile)) {
            @unlink($sessionFile);
        }
    }
}

$twigCacheDir = $projectRoot.'/var/cache/test/twig';
if (is_dir($twigCacheDir)) {
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($twigCacheDir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        if ($item instanceof \SplFileInfo) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    }
}

$normalizedDbPath = str_replace('\\', '/', $dbPath);
$databaseUrl = 'sqlite:///'.ltrim($normalizedDbPath, '/');
if (str_starts_with($normalizedDbPath, '/')) {
    $databaseUrl = 'sqlite:///'.$normalizedDbPath;
}

$e2eEnv = [
    'APP_ENV' => 'test',
    'APP_DEBUG' => '0',
    'DATABASE_URL' => $databaseUrl,
    'DOCTRINE_TEST_DBNAME_SUFFIX' => '',
];

foreach ($e2eEnv as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

// 1. Run real Doctrine migrations on the isolated E2E SQLite database
$resolveMissingExtensionArgs = static function (array $requiredExtensions): array {
    $args = [];
    $extensionDir = ini_get('extension_dir');
    if (!is_string($extensionDir) || $extensionDir === '') {
        return $args;
    }

    $normalizedExtensionDir = rtrim($extensionDir, '/\\');
    foreach ($requiredExtensions as $extension) {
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

// Subprocesses do not inherit `-d` flags from PHP_BINARY; pass `-d extension=pdo_sqlite` only if php.ini omits it.
$childExtArgs = [];
$probeProc = proc_open(
    [PHP_BINARY, '-r', 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $probePipes,
    $projectRoot,
);
if (is_resource($probeProc)) {
    fclose($probePipes[1]);
    fclose($probePipes[2]);
    if (proc_close($probeProc) !== 0) {
        $childExtArgs = $resolveMissingExtensionArgs(['pdo_sqlite']);
    }
}

$baseEnv = getenv();
$childEnv = array_merge(is_array($baseEnv) ? $baseEnv : [], $e2eEnv);
$migrateCmd = array_merge(
    [PHP_BINARY],
    $childExtArgs,
    [
        $projectRoot.'/bin/console',
        'doctrine:migrations:migrate',
        '--no-interaction',
        '--env=test',
    ],
);

$migrateProc = proc_open($migrateCmd, [STDIN, STDOUT, STDERR], $pipes, $projectRoot, $childEnv);
if (!is_resource($migrateProc)) {
    fwrite(STDERR, "[E2E ERROR] Konnte doctrine:migrations:migrate nicht starten.\n");
    exit(1);
}

$migrateExit = proc_close($migrateProc);
if ($migrateExit !== 0) {
    fwrite(STDERR, sprintf("[E2E ERROR] doctrine:migrations:migrate fehlgeschlagen (Exit-Code %d).\n", $migrateExit));
    exit($migrateExit);
}

// 2. Boot test kernel and seed deterministic E2E fixtures
require $autoloadPath;

(new Dotenv())->bootEnv($projectRoot.'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();

try {
    /** @var ContainerInterface $container */
    $container = $kernel->getContainer()->get('test.service_container');

    /** @var CacheItemPoolInterface $cachePool */
    $cachePool = $container->get('cache.app');
    $cachePool->clear();

    $berlinTz = new \DateTimeZone('Europe/Berlin');
    $todayBerlin = new \DateTimeImmutable('now', $berlinTz);
    $isoWeek = IsoWeek::fromDate($todayBerlin);
    $planningYear = $isoWeek->year;

    /** @var CreateCarrierHandler $carrierHandler */
    $carrierHandler = $container->get(CreateCarrierHandler::class);
    $carrier = $carrierHandler->handle(new CreateCarrierCommand(
        name: 'E2E Traeger',
        shortCode: 'e2e',
        loginDomainSuffix: 'test',
        kioskPinRetentionDays: 30,
    ));

    /** @var CreateFacilityHandler $facilityHandler */
    $facilityHandler = $container->get(CreateFacilityHandler::class);
    $facility = $facilityHandler->handle(new CreateFacilityCommand(
        name: 'Kita Sonnenschein E2E',
        type: FacilityType::Kita,
        planningYear: $planningYear,
        breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
        defaultViewDetailLevel: 3,
        carrierId: $carrier->getId(),
    ));

    /** @var UpdateFacilitySettingsHandler $settingsHandler */
    $settingsHandler = $container->get(UpdateFacilitySettingsHandler::class);
    $facility = $settingsHandler->handle(new UpdateFacilitySettingsCommand(
        facilityId: $facility->getId(),
        name: $facility->getName(),
        type: $facility->getType(),
        planningYear: $facility->getPlanningYear(),
        breakCalculationMode: $facility->getBreakCalculationMode(),
        defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
        timeTrackingEnabled: true,
        overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        punchDeviationPromptThresholdMinutes: 5,
        breakGracePeriodMinutes: 10,
        alertWindowDays: 30,
        breakWarningAlertThresholdCount: 3,
        spontaneousOvertimeAlertThresholdMinutes: 120,
        employeesCanViewTeamSchedule: true,
        kioskCardSortOrder: 'alphabetical',
        kioskPinRetentionDays: 30,
        kioskCode: 'e2e-kita',
        updateKioskCode: true,
    ));

    /** @var CreateAreaHandler $areaHandler */
    $areaHandler = $container->get(CreateAreaHandler::class);
    $krippeArea = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
    $elementarArea = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Elementar'));

    $leitungStaffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000018e001');
    $employeeStaffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000018e002');

    $leitungDays = [];
    $employeeDays = [];
    for ($day = 1; $day <= 5; ++$day) {
        $leitungDays[$day] = new DayEntryRecord(dayOfWeek: $day, block1: new ShiftBlockRecord(8, 0, 16, 0));
        $employeeDays[$day] = new DayEntryRecord(dayOfWeek: $day, block1: new ShiftBlockRecord(8, 0, 14, 0));
    }

    /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
    $workspaceRepo = $container->get(PlanningWorkspaceRepositoryInterface::class);
    $workspaceRepo->save(new WorkspaceSnapshot(
        facilityId: $facility->getId(),
        planningYear: $planningYear,
        facilityName: $facility->getName(),
        facilityType: $facility->getType(),
        breakCalculationSetting: BreakCalculationSetting::MinuteExact,
        areas: [
            new FacilityAreaSummary($krippeArea->getId(), $facility->getId(), $krippeArea->getName(), 0),
            new FacilityAreaSummary($elementarArea->getId(), $facility->getId(), $elementarArea->getName(), 1),
        ],
        staffMembers: [
            new StaffMemberRecord(
                id: $leitungStaffId,
                displayName: 'Lena Leitung',
                personnelNumber: 'E2E-001',
                areaId: $krippeArea->getId(),
                isMinor: false,
                weeklyWorkDays: 5,
                weeklyHours: 39.0,
                annualLeaveDays: 30.0,
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: 0.0,
                regenerationDays: 0.0,
                sortOrder: 0,
                isActive: true,
            ),
            new StaffMemberRecord(
                id: $employeeStaffId,
                displayName: 'Mila Mitarbeiter',
                personnelNumber: 'E2E-002',
                areaId: $elementarArea->getId(),
                isMinor: false,
                weeklyWorkDays: 5,
                weeklyHours: 30.0,
                annualLeaveDays: 30.0,
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: 0.0,
                regenerationDays: 0.0,
                sortOrder: 1,
                isActive: true,
            ),
        ],
        weeks: [
            (new WeekScheduleRecord(
                weekNumber: $isoWeek->week,
                facilityDayNotices: [
                    1 => 'Teamrunde 13:30 Uhr',
                ],
                employeeRows: [
                    new EmployeeWeekRecord(staffId: $leitungStaffId, days: $leitungDays),
                    new EmployeeWeekRecord(staffId: $employeeStaffId, days: $employeeDays),
                ],
            ))->markPublished(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ],
    ));

    $leitungEmail = 'leitung.e2e@example.test';
    $leitungPassword = 'E2ePassword123!';
    $employeeEmail = 'mitarbeiter.e2e@example.test';
    $employeePassword = 'E2ePassword123!';
    $employeePin = '2468';

    /** @var CreateUserHandler $userHandler */
    $userHandler = $container->get(CreateUserHandler::class);
    $userHandler->handle(new CreateUserCommand(
        email: $leitungEmail,
        displayName: 'Lena Leitung',
        plainPassword: $leitungPassword,
        role: UserRole::Leitung,
        facilityId: $facility->getId(),
        linkedStaffId: $leitungStaffId,
        mustChangePassword: false,
    ));

    $userHandler->handle(new CreateUserCommand(
        email: $employeeEmail,
        displayName: 'Mila Mitarbeiter',
        plainPassword: $employeePassword,
        role: UserRole::Mitarbeiter,
        facilityId: $facility->getId(),
        linkedStaffId: $employeeStaffId,
        mustChangePassword: false,
    ));

    $fixturePayload = [
        'facilityId' => $facility->getIdString(),
        'facilityName' => $facility->getName(),
        'kioskCode' => 'e2e-kita',
        'year' => $planningYear,
        'week' => $isoWeek->week,
        'leitungEmail' => $leitungEmail,
        'leitungPassword' => $leitungPassword,
        'leitungDisplayName' => 'Lena Leitung',
        'employeeEmail' => $employeeEmail,
        'employeePassword' => $employeePassword,
        'employeeDisplayName' => 'Mila Mitarbeiter',
        'employeePin' => $employeePin,
    ];

    file_put_contents(
        $e2eDir.'/fixture.json',
        json_encode($fixturePayload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
    );

    fwrite(STDOUT, sprintf(
        "[E2E OK] Isolierte SQLite-DB unter var/e2e/e2e.sqlite initialisiert (Facility %s, KW %d/%d).\n",
        $facility->getIdString(),
        $isoWeek->week,
        $planningYear,
    ));
} finally {
    $kernel->shutdown();
}
