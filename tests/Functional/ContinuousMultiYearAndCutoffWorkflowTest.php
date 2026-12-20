<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Support\MutableClock;

final class ContinuousMultiYearAndCutoffWorkflowTest extends DatabaseWebTestCase
{
    public function testContinuousMultiYearShiftPlanningAcross2026And2027WithoutSettingChange(): void
    {
        $facility = $this->createFacility('Kita Fortlaufend DB', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Jahreswechsel',
            personnelNumber: 'CW-1',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            isActive: true,
        ));

        $leitung = $this->createUser(
            email: 'leitung-multiyear@example.test',
            displayName: 'Leitung MultiYear',
            plainPassword: 'PasswordMultiYear123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // 0. /schedule default landing uses ClockInterface::now() (not locked to an outdated planningYear)
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-06 09:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->client->request('GET', sprintf('/facilities/%s/schedule', $facility->getIdString()));
        self::assertResponseRedirects(sprintf('/facilities/%s/schedule/2027/1', $facility->getIdString()));

        // 1. Open KW 52/2026 (December 2026) and save a shift
        $crawler2026 = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/52?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[data-year-select]');
        self::assertSelectorTextContains('body', 'Clara Jahreswechsel');
        $csrf2026 = (string) $crawler2026->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/52/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf2026,
            ],
            content: json_encode([
                'detailLevel' => 6,
                'facilityDayNotices' => [],
                'rows' => [
                    [
                        'staffId' => $staff->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '17:00', 'dayNote' => 'Dezember-Dienst'],
                        ],
                    ],
                ],
            ], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // 2. Navigate next week: KW 52/2026 -> KW 53/2026 -> KW 01/2027
        $nextLink53 = $crawler2026->filter('a[data-nav-link]')->eq(1)->attr('href');
        self::assertNotNull($nextLink53);
        self::assertStringContainsString('/schedule/2026/53', $nextLink53);

        $crawler53 = $this->client->request('GET', $nextLink53);
        self::assertResponseIsSuccessful();
        $nextLink2027 = $crawler53->filter('a[data-nav-link]')->eq(1)->attr('href');
        self::assertNotNull($nextLink2027);
        self::assertStringContainsString('/schedule/2027/1', $nextLink2027);

        // 3. Plan & save shifts in January 2027 (KW 01/2027) WITHOUT changing facility.planningYear!
        $crawler2027 = $this->client->request('GET', $nextLink2027);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Clara Jahreswechsel');
        $csrf2027 = (string) $crawler2027->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2027/1/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf2027,
            ],
            content: json_encode([
                'detailLevel' => 6,
                'facilityDayNotices' => [],
                'rows' => [
                    [
                        'staffId' => $staff->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => '16:00', 'dayNote' => 'Januar-2027-Dienst'],
                        ],
                    ],
                ],
            ], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // 4. Navigate back to KW 52/2026 -> BOTH 2026 and 2027 shifts remain intact & editable!
        $this->entityManager->clear();
        $reloaded2026 = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/52?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dezember-Dienst', (string) $this->client->getResponse()->getContent());
        self::assertSame('08:00', $reloaded2026->filter('[data-day-cell][data-day="1"] input[data-field="block1Start"]')->attr('value'));

        $reloaded2027 = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Januar-2027-Dienst', (string) $this->client->getResponse()->getContent());
        self::assertSame('07:30', $reloaded2027->filter('[data-day-cell][data-day="1"] input[data-field="block1Start"]')->attr('value'));

        // 5. Non-destructive Annual Rollover 2026 -> 2027 transfers balances AND preserves pre-planned KW 01/2027 AND keeps 2026 readable!
        $rolloverCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'weder geloescht noch gesperrt');
        self::assertSelectorTextContains('body', 'bleiben erhalten');

        $rolloverForm = $rolloverCrawler->filter('#year-rollover-execute-form')->form([
            'carry_over_leave' => '1',
            'carry_over_overtime' => '1',
            'confirm_overwrite' => '1',
        ]);
        $this->client->submit($rolloverForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/reports/annual/2027', $facility->getIdString()));

        // Verify 2027 pre-planned shift in KW 01/2027 is STILL intact after rollover!
        $afterRollover2027 = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('07:30', $afterRollover2027->filter('[data-day-cell][data-day="1"] input[data-field="block1Start"]')->attr('value'));
        self::assertStringContainsString('Januar-2027-Dienst', (string) $this->client->getResponse()->getContent());

        // Verify closed period 2026 remains fully viewable in Schedule and Annual Summary!
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/52?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dezember-Dienst', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Jahreszusammenfassung 2026');
    }

    public function testCarrierCutoffInheritanceFacilityOverrideAndKitaJahrAnnualSummary(): void
    {
        $admin = $this->createUser(
            email: 'admin-cutoff@example.test',
            displayName: 'Admin Stichtag',
            plainPassword: 'PasswordCutoff123!',
            role: UserRole::SuperAdmin,
        );
        $this->loginUserWithMfa($admin);

        // 1. Create Carrier with Kita-Jahr 31.07. cut-off via UI form
        $carrierCrawler = $this->client->request('GET', '/carriers');
        self::assertResponseIsSuccessful();
        $createCarrierForm = $carrierCrawler->selectButton('Traeger anlegen')->form([
            'name' => 'Traeger Kita-Jahr',
            'short_code' => 'tkj',
            'login_domain_suffix' => 'de',
            'annual_summary_cutoff_day' => '31',
            'annual_summary_cutoff_month' => '7',
        ]);
        $this->client->submit($createCarrierForm);
        self::assertResponseRedirects('/carriers');

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '31.07. (Kita-Jahr)');

        /** @var CarrierRepositoryInterface $carrierRepo */
        $carrierRepo = static::getContainer()->get(CarrierRepositoryInterface::class);
        $carrier = $carrierRepo->findByShortCode('tkj');
        self::assertNotNull($carrier);
        self::assertTrue($carrier->getAnnualSummaryCutoffDate()->equals(AnnualCutoffDate::kitaYear()));

        // 2. Create two sibling facilities under this Carrier
        $kitaA = $this->createFacility('Kita A Stichtag', FacilityType::Kita, 2026, $carrier->getId());
        $kitaB = $this->createFacility('Kita B Geschwister', FacilityType::Kita, 2026, $carrier->getId());

        /** @var FacilityDirectoryInterface $facilityDirectory */
        $facilityDirectory = static::getContainer()->get(FacilityDirectoryInterface::class);
        $summaryA = $facilityDirectory->findSummaryById($kitaA->getId());
        $summaryB = $facilityDirectory->findSummaryById($kitaB->getId());
        self::assertNotNull($summaryA);
        self::assertNotNull($summaryB);
        self::assertSame('31.07.', $summaryA->annualSummaryCutoffDate->formatGerman());
        self::assertFalse($summaryA->annualSummaryCutoffIsOverridden);
        self::assertSame('31.07.', $summaryB->annualSummaryCutoffDate->formatGerman());
        self::assertFalse($summaryB->annualSummaryCutoffIsOverridden);

        // 3. Populate shifts on Kita A across Nov 2025 (KW 46/2025), Feb 2026 (KW 06/2026), and Oct 2026 (KW 42/2026)
        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $kitaA->getId(),
            displayName: 'Berta KitaJahr',
            personnelNumber: 'BK-1',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            isActive: true,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snap2026 = $workspaceRepo->load($kitaA->getId(), 2026);
        self::assertNotNull($snap2026);

        // Save KW 46/2025 (+30m overtime, 1 Urlaub) in 2025
        $snap2025 = new WorkspaceSnapshot(
            facilityId: $kitaA->getId(),
            planningYear: 2025,
            facilityName: $kitaA->getName(),
            facilityType: $kitaA->getType(),
            breakCalculationSetting: $summaryA->breakCalculationSetting,
            staffMembers: $snap2026->staffMembers,
            weeks: [
                new WeekScheduleRecord(46, employeeRows: [
                    new EmployeeWeekRecord($staffA->id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // +30m
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                        4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                        5 => new DayEntryRecord(5, dayNote: 'Urlaub'), // -1.0 leave
                    ]),
                ]),
            ],
        );
        $workspaceRepo->save($snap2025);

        // Save KW 06/2026 (+30m overtime, 1 K) AND KW 42/2026 (+60m overtime = 2 days +30m, 1 BU) in 2026
        $workspaceRepo->save($snap2026->withWeeks([
            new WeekScheduleRecord(6, employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // +30m
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                    3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                    4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                    5 => new DayEntryRecord(5, dayNote: 'K'),
                ]),
            ]),
            new WeekScheduleRecord(42, employeeRows: [
                new EmployeeWeekRecord($staffA->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 17, 0)), // +30m
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 17, 0)), // +30m
                    3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                    4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                    5 => new DayEntryRecord(5, dayNote: 'BU'),
                ]),
            ]),
        ]));

        // 4. Verify Kita A Annual Summary under inherited 31.07. cut-off:
        // Period 2025/2026 (endYear 2026): Nov 2025 (+30m, -1 Urlaub) + Feb 2026 (+30m, 1 K) => +01:00, leave 29,00
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $kitaA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '2025/2026 (01.08.2025 - 31.07.2026)');
        self::assertSelectorTextContains('body', 'Stichtag 31.07.');
        self::assertSelectorTextContains('body', '+01:00');
        self::assertSelectorTextContains('body', '29,00');

        // Period 2026/2027 (endYear 2027): Oct 2026 (+01:00, 1 BU, leave 30,00)
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2027', $kitaA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '2026/2027 (01.08.2026 - 31.07.2027)');
        self::assertSelectorTextContains('body', '+01:00');
        self::assertSelectorTextContains('body', '30,00');

        // 5. Override Kita A cut-off to 31.12. via Facility Settings UI
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $kitaA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Vom Traeger uebernehmen (aktuell 31.07.)');

        $settingsForm = $settingsCrawler->selectButton('Einstellungen speichern')->form([
            'annual_summary_cutoff_mode' => 'override',
            'annual_summary_cutoff_day' => '31',
            'annual_summary_cutoff_month' => '12',
        ]);
        $this->client->submit($settingsForm);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $kitaA->getIdString()));

        $this->entityManager->clear();
        $reloadedSummaryA = $facilityDirectory->findSummaryById($kitaA->getId());
        $reloadedSummaryB = $facilityDirectory->findSummaryById($kitaB->getId());
        self::assertNotNull($reloadedSummaryA);
        self::assertNotNull($reloadedSummaryB);
        self::assertSame('31.12.', $reloadedSummaryA->annualSummaryCutoffDate->formatGerman());
        self::assertTrue($reloadedSummaryA->annualSummaryCutoffIsOverridden);
        // Sibling facility Kita B STILL inherits 31.07.!
        self::assertSame('31.07.', $reloadedSummaryB->annualSummaryCutoffDate->formatGerman());
        self::assertFalse($reloadedSummaryB->annualSummaryCutoffIsOverridden);

        // Now Kita A's Annual Summary 2026 covers 01.01.2026 - 31.12.2026: Feb 2026 (+30m) + Oct 2026 (+60m) = +01:30!
        $this->client->request('GET', sprintf('/facilities/%s/reports/annual-summary?year=2026', $kitaA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '2026 (01.01.2026 - 31.12.2026)');
        self::assertSelectorTextContains('body', '+01:30');
    }
}
