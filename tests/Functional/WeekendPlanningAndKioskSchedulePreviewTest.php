<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Support\MutableClock;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\EmployeeWeekEntryEntity;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\WeekScheduleEntity;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class WeekendPlanningAndKioskSchedulePreviewTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /** @var CacheItemPoolInterface $cachePool */
        $cachePool = static::getContainer()->get('cache.app');
        $cachePool->clear();
    }

    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testWeekendPlanningSaveAutoDisplayOvertimeReportsAndAutoFillGuardrailInDatabaseMode(): void
    {
        $facility = $this->createFacility('Kita Sommerfest DB', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Hannah Fest',
            areaId: $area->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
        ));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Jonas Team',
            areaId: $area->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        // Configure both a Mo-Fr rule AND a Saturday rule to verify default auto-fill stays strictly Mo-Fr!
        $config = AutomationConfigRecord::withDefaultShiftTypes()->withStaffingRules([
            new StaffingRuleRecord('rule-mofr', 'Kernzeit', $area->getId(), [1, 2, 3, 4, 5], null, 8, 0, 15, 0, 1, null, null, 1),
            new StaffingRuleRecord('rule-sat', 'Samstagsfest', $area->getId(), [6], null, 9, 0, 14, 0, 2, null, null, 1),
        ]);
        $workspaceRepo->save($snapshot->withAutomationConfig($config));

        $leitung = $this->createUser('leitung-weekend@example.test', 'Leitung Fest', 'PasswordWeekend1!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);

        // 1. Standard week starts clean Mo-Fr (weekend collapsed)
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('0', $crawler->filter('[data-schedule-matrix]')->attr('data-show-weekend'));
        self::assertSame('0', $crawler->filter('[data-schedule-matrix]')->attr('data-has-weekend-entries'));
        self::assertStringContainsString('Wochenende (Sa/So) einblenden', $crawler->filter('[data-weekend-toggle]')->text());

        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // 2. Plan Mo-Fr 8h net (08:00-16:30) + Saturday Kita Sommerfest (dayOfWeek = 6, 09:00-14:00) via POST /save
        $savePayload = [
            'detailLevel' => 6,
            'showWeekend' => true,
            'rows' => [
                [
                    'staffId' => $ma1->id->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '4' => ['dayOfWeek' => 4, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '5' => ['dayOfWeek' => 5, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        '6' => ['dayOfWeek' => 6, 'block1Start' => '09:00', 'block1End' => '14:00', 'dayNote' => 'Kita Sommerfest'],
                    ],
                ],
                [
                    'staffId' => $ma2->id->toString(),
                    'days' => [],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/10/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, saved: bool, schedule: array<string, mixed>} $saveData */
        $saveData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($saveData['ok']);
        self::assertTrue($saveData['schedule']['hasWeekendEntries']);
        self::assertTrue($saveData['schedule']['showWeekend']);

        $ma1Row = null;
        foreach ($saveData['schedule']['rows'] as $row) {
            if ($row['staffId'] === $ma1->id->toString()) {
                $ma1Row = $row;
                break;
            }
        }
        self::assertNotNull($ma1Row);
        // Weekly target MUST remain 40:00 (2400 min); actual = 45:00 (2700 min); overtime = +05:00 (+300 min)
        self::assertSame(2400, $ma1Row['weeklyTargetMinutes']);
        self::assertSame(2700, $ma1Row['weeklyActualMinutes']);
        self::assertSame(300, $ma1Row['weeklyDeltaMinutes']);
        self::assertSame('09:00', $ma1Row['days']['6']['block1']['start']);
        self::assertSame('14:00', $ma1Row['days']['6']['block1']['end']);
        self::assertSame('Kita Sommerfest', $ma1Row['days']['6']['dayNote']);

        // 3. Reloading KW 10 automatically displays Sa/So columns without ?weekend=1
        $reloaded = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('1', $reloaded->filter('[data-schedule-matrix]')->attr('data-show-weekend'));
        self::assertSame('1', $reloaded->filter('[data-schedule-matrix]')->attr('data-has-weekend-entries'));
        self::assertStringContainsString('Wochenende (Sa/So) aktiv', $reloaded->filter('[data-weekend-toggle]')->text());

        // 4. Running /fill-remaining WITHOUT includeWeekend keeps Sa/So strictly manual (0 new Sa/So shifts!)
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/10/fill-remaining', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => (string) $reloaded->filter('[data-schedule-matrix]')->attr('data-csrf-token'),
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool, schedule: array<string, mixed>} $fillData */
        $fillData = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($fillData['ok']);

        $rowsById = [];
        foreach ($fillData['schedule']['rows'] as $row) {
            $rowsById[$row['staffId']] = $row;
        }
        // Manual Saturday shift on MA 1 remains intact
        self::assertSame('09:00', $rowsById[$ma1->id->toString()]['days']['6']['block1']['start']);
        // MA 2 got Mo-Fr shifts, but ZERO automated Saturday or Sunday shifts!
        self::assertNotNull($rowsById[$ma2->id->toString()]['days']['1']['block1']);
        self::assertNull($rowsById[$ma2->id->toString()]['days']['6']['block1']);
        self::assertNull($rowsById[$ma2->id->toString()]['days']['7']['block1']);

        // 5. Area Schedule automatically shows Saturday column with 09:00 - 14:00
        $areaCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/10', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $areaText = $areaCrawler->filter('.area-schedule-table')->text();
        self::assertStringContainsString('Sa 07.03.', $areaText);
        self::assertStringContainsString('09:00 - 14:00', $areaText);
        self::assertStringContainsString('Kita Sommerfest', $areaText);

        // 6. Monthly Timesheet for March 2026 includes Saturday 07.03.2026 hours & overtime
        $timesheetCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facility->getIdString(), $ma1->id->toString()));
        self::assertResponseIsSuccessful();
        $timesheetText = $timesheetCrawler->filter('.timesheet-table')->text();
        self::assertStringContainsString('07.03.2026', $timesheetText);
        self::assertStringContainsString('09:00', $timesheetText);
        self::assertStringContainsString('14:00', $timesheetText);
        self::assertStringContainsString('Kita Sommerfest', $timesheetText);
        self::assertStringContainsString('45:00', $timesheetText);
        self::assertStringContainsString('40:00', $timesheetText);

        // 7. Annual Summary includes Saturday overtime (+05:00) without inflating contract target
        $annualCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $annualText = $annualCrawler->text();
        self::assertStringContainsString('Hannah Fest', $annualText);
        self::assertStringContainsString('45:00', $annualText);
        self::assertStringContainsString('+05:00', $annualText);
    }

    public function testFileZipModeRoundTripPreservesSaturdayAndSundayEntriesWithZeroDbRows(): void
    {
        $facility = $this->createFacility('Kita Weekend FileZip', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $leitung = $this->createUser('leitung-zip-wknd@example.test', 'Leitung Zip Weekend', 'PasswordZipWknd1!', UserRole::Leitung, $facility->getId());
        $this->client->loginUser($leitung);

        // Initialize FileZip workspace
        $wsCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
        $this->client->submit($wsCrawler->selectButton('Neuen leeren Arbeitsbereich starten')->form());
        self::assertResponseRedirects();

        // Add staff member
        $staffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        $this->client->submit($staffCrawler->selectButton('Mitarbeiter speichern')->form([
            'display_name' => 'Paula ZipFest',
            'weekly_work_days' => '5',
            'weekly_hours' => '40.0',
            'annual_leave_days' => '30.0',
        ]));
        self::assertResponseRedirects();

        // Save Saturday (6) & Sunday (7) event shifts in KW 12
        $schedCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/12?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $csrfToken = (string) $schedCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $staffId = (string) $schedCrawler->filter('[data-employee-row]')->first()->attr('data-staff-id');

        $payload = [
            'detailLevel' => 6,
            'showWeekend' => true,
            'facilityDayNotices' => [
                '6' => 'Tag der offenen Tuer',
            ],
            'rows' => [
                [
                    'staffId' => $staffId,
                    'days' => [
                        '6' => ['dayOfWeek' => 6, 'block1Start' => '09:00', 'block1End' => '14:00', 'dayNote' => 'Sommerfest'],
                        '7' => ['dayOfWeek' => 7, 'block1Start' => '10:00', 'block1End' => '13:00', 'dayNote' => 'Abbau'],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/12/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // Download .zip archive
        $this->client->request('GET', sprintf('/facilities/%s/workspace/download?year=2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $zipBinary = (string) $this->client->getResponse()->getContent();
        self::assertNotEmpty($zipBinary);

        $tempZipPath = sys_get_temp_dir().'/weekend_roundtrip_'.bin2hex(random_bytes(6)).'.zip';
        file_put_contents($tempZipPath, $zipBinary);

        try {
            // Clear session first, then re-upload .zip and verify Saturday & Sunday entries survived intact
            $wsPage = $this->client->request('GET', sprintf('/facilities/%s/workspace?year=2026', $facility->getIdString()));
            $this->client->submit($wsPage->selectButton('Sitzung schliessen')->form());

            $uploadCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace', $facility->getIdString()));
            $uploadForm = $uploadCrawler->selectButton('ZIP-Datei hochladen & weiterarbeiten')->form();
            $this->client->request(
                'POST',
                $uploadForm->getUri(),
                $uploadForm->getPhpValues(),
                ['workspace_archive' => new UploadedFile($tempZipPath, 'workspace.zip', 'application/zip', null, true)],
            );
            self::assertResponseRedirects();

            $afterReload = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/12?detail=6', $facility->getIdString()));
            self::assertResponseIsSuccessful();
            self::assertSame('1', $afterReload->filter('[data-schedule-matrix]')->attr('data-has-weekend-entries'));
            self::assertSame('1', $afterReload->filter('[data-schedule-matrix]')->attr('data-show-weekend'));

            $satCell = $afterReload->filter('[data-day-cell][data-day="6"]');
            self::assertSame('09:00', $satCell->filter('[data-field="block1Start"]')->attr('value'));
            self::assertSame('14:00', $satCell->filter('[data-field="block1End"]')->attr('value'));
            self::assertSame('Sommerfest', $satCell->filter('[data-field="dayNote"]')->attr('value'));

            $sunCell = $afterReload->filter('[data-day-cell][data-day="7"]');
            self::assertSame('10:00', $sunCell->filter('[data-field="block1Start"]')->attr('value'));
            self::assertSame('13:00', $sunCell->filter('[data-field="block1End"]')->attr('value'));
            self::assertSame('Abbau', $sunCell->filter('[data-field="dayNote"]')->attr('value'));

            // Zero server DB rows persisted in FileZip mode
            $this->entityManager->clear();
            self::assertSame(0, $this->entityManager->getRepository(WeekScheduleEntity::class)->count([]));
            self::assertSame(0, $this->entityManager->getRepository(EmployeeWeekEntryEntity::class)->count([]));
        } finally {
            @unlink($tempZipPath);
        }
    }

    public function testKioskPunchShowsReadOnlyTodayAndNextPlannedWorkdayWeekendAwareAndPunchesOnSaturday(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        // Friday 18.12.2026 (KW 51/2026) -> next Monday is 21.12.2026 (KW 52/2026)
        $clock->setNow(new \DateTimeImmutable('2026-12-18 07:30:00', $utc));

        $facility = $this->createKioskEnabledFacility('Kita Kiosk Vorschau', 'kita-vorschau', 2026);
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000012b501');

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $week51 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-18', $utc));
        $week52 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-21', $utc));

        $baseSnapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Nora Vorschau',
                    personnelNumber: 'PN-501',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $week51->week,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            5 => new DayEntryRecord(5, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                        ]),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 08:00:00', $utc)),
                (new WeekScheduleRecord(
                    weekNumber: $week52->week,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                        ]),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-01 08:00:00', $utc)),
            ],
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save($baseSnapshot);

        $employee = $this->createUser(
            email: 'nora.vorschau@example.test',
            displayName: 'Nora Vorschau',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        // Enroll PIN and log into Kiosk punch-only session
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());

        $crawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($crawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $employee->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '2468',
            'pin_confirm' => '2468',
        ]));

        $pinCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '2468',
        ]));
        self::assertResponseRedirects($punchUrl);
        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // 1. Friday with free weekend: Today = Friday 07:30-15:30, Next = Monday 21.12.2026 07:30-15:30
        $todayText = $punchCrawler->filter('[data-schedule-preview-today]')->text();
        $nextText = $punchCrawler->filter('[data-schedule-preview-next]')->text();

        self::assertStringContainsString('Mein Dienst heute', $todayText);
        self::assertStringContainsString('Freitag, 18.12.2026', $todayText);
        self::assertStringContainsString('07:30 - 15:30', $todayText);
        self::assertStringContainsString('Krippe', $todayText);

        self::assertStringContainsString('Naechster geplanter Dienst', $nextText);
        self::assertStringContainsString('Montag, 21.12.2026', $nextText);
        self::assertStringContainsString('07:30 - 15:30', $nextText);

        // Strictly read-only & Kiosk Firewall safe: ZERO links inside schedule strip, ZERO /schedule links on page!
        self::assertCount(0, $punchCrawler->filter('[data-upcoming-schedule-strip] a'));
        self::assertCount(0, $punchCrawler->filter('a[href*="/schedule"]'));

        // 2. Plan and publish a Saturday Kita Sommerfest shift (19.12.2026, dayOfWeek = 6, 09:00-14:00)
        $snapshotWithSaturday = $baseSnapshot->withWeeks([
            (new WeekScheduleRecord(
                weekNumber: $week51->week,
                employeeRows: [
                    new EmployeeWeekRecord($staffId, [
                        5 => new DayEntryRecord(5, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                        6 => new DayEntryRecord(6, block1: new ShiftBlockRecord(9, 0, 14, 0), dayNote: 'Kita Sommerfest'),
                    ]),
                ],
            ))->markPublished(new \DateTimeImmutable('2026-12-18 07:00:00', $utc)),
            (new WeekScheduleRecord(
                weekNumber: $week52->week,
                employeeRows: [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 30, 15, 30)),
                    ]),
                ],
            ))->markPublished(new \DateTimeImmutable('2026-12-01 08:00:00', $utc)),
        ]);
        $workspaceRepo->save($snapshotWithSaturday);

        // Reload Kiosk on Friday -> Next Planned Workday MUST now show Saturday 19.12.2026!
        $fridayReload = $this->client->request('GET', $punchUrl);
        self::assertResponseIsSuccessful();
        $nextWithSatText = $fridayReload->filter('[data-schedule-preview-next]')->text();
        self::assertStringContainsString('Samstag, 19.12.2026', $nextWithSatText);
        self::assertStringContainsString('09:00 - 14:00', $nextWithSatText);
        self::assertStringContainsString('Kita Sommerfest', $nextWithSatText);

        // 3. Log out cleanly, advance clock to Saturday 19.12.2026 09:00:00 -> Kiosk recognizes Saturday's planned shift & allows punch-in!
        $this->client->submit($fridayReload->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($kioskUrl);

        $clock->setNow(new \DateTimeImmutable('2026-12-19 09:00:00', $utc));
        $pinCrawlerSat = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($pinCrawlerSat->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $employee->getIdString(),
            'pin' => '2468',
        ]));
        self::assertResponseRedirects($punchUrl);
        $satPunchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $satSummaryText = $satPunchCrawler->filter('[data-live-summary-grid]')->text();
        self::assertStringContainsString('09:00 - 14:00', $satSummaryText);
        self::assertStringContainsString('05:00 h', $satSummaryText);

        self::assertStringContainsString('Samstag, 19.12.2026', $satPunchCrawler->filter('[data-schedule-preview-today]')->text());
        self::assertStringContainsString('Montag, 21.12.2026', $satPunchCrawler->filter('[data-schedule-preview-next]')->text());

        // Punch in on Saturday succeeds cleanly
        $this->client->submit($satPunchCrawler->selectButton('Einchecken')->form());
        self::assertResponseRedirects($punchUrl);
        $afterCheckIn = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Anwesend (arbeitet)', $afterCheckIn->filter('[data-punch-status-badge]')->text());
    }

    private function createKioskEnabledFacility(string $name, ?string $kioskCode, int $planningYear): FacilityEntity
    {
        $facility = $this->createFacility(
            name: $name,
            type: FacilityType::Kita,
            planningYear: $planningYear,
            storageMode: FacilityStorageMode::Database,
        );

        /** @var UpdateFacilitySettingsHandler $updateHandler */
        $updateHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);

        return $updateHandler->handle(new UpdateFacilitySettingsCommand(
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
            kioskCode: $kioskCode,
            updateKioskCode: $kioskCode !== null,
        ));
    }
}
