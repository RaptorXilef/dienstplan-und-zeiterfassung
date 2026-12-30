<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleHandler;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleQuery;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\WorkspaceStorage\Infrastructure\Archive\StaffExtendedProfileCodec;
use Symfony\Component\DomCrawler\Crawler;

final class Phase30ABugfixesAndStaffFormWorkflowTest extends DatabaseWebTestCase
{
    public function testFix1CrossYearReportingDropdownsAndRbacScoping(): void
    {
        $facility = $this->createFacility('Kita Dropdown 30A', FacilityType::Kita, 2027);

        /** @var CreateAreaHandler $addArea */
        $addArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $addArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe A'));
        $areaB = $addArea->handle(new CreateAreaCommand($facility->getId(), 'Gruppe B'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffAlpha = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Alpha Bestand',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
        ));

        // Simulate stale 2026 snapshot frozen by saving 2026-W53 while only Alpha existed
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);
        $snapshot2027Initial = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snapshot2027Initial);
        $scopedWriter->saveWeekWithRosterFallback(
            facilityId: $facility->getId(),
            planningYear: 2026,
            week: new WeekScheduleRecord(weekNumber: 53, facilityDayNotices: [], employeeRows: []),
            shouldPersistWeek: true,
            fallbackStaffMembers: [$staffAlpha],
            fallbackAutomationConfig: $snapshot2027Initial->automationConfig,
        );

        // Now create additional staff in facility.planningYear = 2027
        $staffBeta = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Beta Einstieg',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2026-12-29',
        ));
        $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Gamma Bereich B',
            areaId: $areaB->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 30.0,
        ));
        $staffFuture = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Zeta Zukunft 2027',
            areaId: $areaA->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2027-02-01',
        ));

        $leitung = $this->createUser(
            email: 'leitung-30a-fix1@example.test',
            displayName: 'Leitung Fix1',
            plainPassword: 'Fix1Password123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $areaPlaner = $this->createUser(
            email: 'planer-30a-fix1@example.test',
            displayName: 'Planer Bereich A',
            plainPassword: 'Fix1Password123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaA->getId()],
        );
        $mitarbeiter = $this->createUser(
            email: 'ma-30a-fix1@example.test',
            displayName: 'Mitarbeiter Alpha',
            plainPassword: 'Fix1Password123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAlpha->id,
        );

        // 1. Leitung sees all 3 overlapping staff in 2026 across Hub, Timesheet, Einzel-Dienstplan, and Calendar (never Zeta 2027)
        $this->client->loginUser($leitung);
        $hubCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports?year=2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $expectedThree = ['Alpha Bestand', 'Beta Einstieg', 'Gamma Bereich B'];
        self::assertSame($expectedThree, self::extractOptionTexts($hubCrawler, '#hub-timesheet-staff option'));
        self::assertSame($expectedThree, self::extractOptionTexts($hubCrawler, '#hub-calendar-staff option'));
        self::assertSame($expectedThree, self::extractOptionTexts($hubCrawler, '#hub-period-staff option'));
        self::assertNotContains($staffFuture->displayName, self::extractOptionTexts($hubCrawler, '#hub-timesheet-staff option'));

        $tsCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staffAlpha->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame($expectedThree, self::extractOptionTexts($tsCrawler, '#timesheet-staff-select option'));

        $periodCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/employee-schedule/%s?preset=month&year=2026', $facility->getIdString(), $staffAlpha->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame($expectedThree, self::extractOptionTexts($periodCrawler, '#period-staff-switch option'));

        $calCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/12/%s', $facility->getIdString(), $staffAlpha->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame($expectedThree, self::extractOptionTexts($calCrawler, '#cal-month-staff-select option'));

        // 2. Area-restricted Planer sees ONLY Area A staff (Alpha + Beta), NEVER Area B (Gamma)
        $this->client->loginUser($areaPlaner);
        $planerCalCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/12/%s', $facility->getIdString(), $staffAlpha->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame(['Alpha Bestand', 'Beta Einstieg'], self::extractOptionTexts($planerCalCrawler, '#cal-month-staff-select option'));

        $planerPeriodCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/employee-schedule/%s?preset=month&year=2026', $facility->getIdString(), $staffAlpha->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame(['Alpha Bestand', 'Beta Einstieg'], self::extractOptionTexts($planerPeriodCrawler, '#period-staff-switch option'));

        // 3. Mitarbeiter sees strictly own staff and receives 403 for colleagues
        $this->client->loginUser($mitarbeiter);
        $maHubCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports?year=2026', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(['Alpha Bestand'], self::extractOptionTexts($maHubCrawler, '#hub-timesheet-staff option'));
        self::assertCount(0, $maHubCrawler->filter('#hub-calendar-staff'));
        self::assertCount(0, $maHubCrawler->filter('#hub-period-staff'));

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staffBeta->id->toString()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testFix2LinkedManagementRolesTimeOnlyOwnClockCalendarAndTimesheet(): void
    {
        $carrier = $this->createCarrier('Traeger 30A SelfService');
        $facilityA = $this->createFacility('Kita Stamm 30A', FacilityType::Kita, 2026, $carrier->getId());
        $facilityB = $this->createFacility('Kita Region 30A', FacilityType::Kita, 2026, $carrier->getId());

        /** @var UpdateFacilitySettingsHandler $updateSettings */
        $updateSettings = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $updateSettings->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facilityA->getId(),
            name: 'Kita Stamm 30A',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: $facilityA->getBreakCalculationMode(),
            defaultViewDetailLevel: 2,
            timeTrackingEnabled: true,
        ));
        $updateSettings->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facilityB->getId(),
            name: 'Kita Region 30A',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: $facilityB->getBreakCalculationMode(),
            defaultViewDetailLevel: 2,
            timeTrackingEnabled: true,
        ));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $leadTimeOnlyStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Leitung Freigestellt',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            isScheduledInRoster: false,
        ));
        $regionalTimeOnlyStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Regionalleitung Freigestellt',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            isScheduledInRoster: false,
        ));

        $leitung = $this->createUser(
            email: 'leitung-timeonly-30a@example.test',
            displayName: 'Leitung Freigestellt',
            plainPassword: 'SelfServicePass123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
            linkedStaffId: $leadTimeOnlyStaff->id,
        );
        $regionalLead = $this->createUser(
            email: 'regional-timeonly-30a@example.test',
            displayName: 'Regionalleitung Freigestellt',
            plainPassword: 'SelfServicePass123!',
            role: UserRole::RegionalLead,
            linkedStaffId: $regionalTimeOnlyStaff->id,
            carrierId: $carrier->getId(),
            regionalFacilityIds: [$facilityB->getId()],
        );

        // 1. Linked Leitung (isScheduledInRoster = false) sees top-level self-service links + Mitarbeiter-Kalender and opens all 3 with 200 OK
        $this->client->loginUser($leitung);
        $dashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();

        // Sidebar: Mein Kalender is promoted directly in Mein Bereich primary list (not inside details.app-nav-more)
        self::assertCount(1, $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_calendar"]'));
        self::assertCount(0, $dashCrawler->filter('nav.app-sidebar-nav details.app-nav-more a[data-nav-item="my_calendar"]'));
        self::assertCount(1, $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_time_tracking"]'));
        self::assertCount(1, $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_reporting"]'));
        self::assertCount(1, $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="reporting_calendar"]'));
        self::assertCount(0, $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_schedule"]'));

        // Dashboard Schnellzugriff has Mein Kalender & Meine Zeiterfassung
        self::assertSelectorTextContains('.dashboard-quick-links', 'Mein Kalender');
        self::assertSelectorTextContains('.dashboard-quick-links', 'Meine Zeiterfassung');

        $clockHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_time_tracking"]')->attr('href');
        $calendarHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_calendar"]')->attr('href');
        $timesheetHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_reporting"]')->attr('href');
        self::assertNotNull($clockHref);
        self::assertNotNull($calendarHref);
        self::assertNotNull($timesheetHref);

        $this->client->followRedirects(true);
        $this->client->request('GET', $clockHref);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $calendarHref);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $timesheetHref);
        self::assertResponseIsSuccessful();
        $this->client->followRedirects(false);

        // 2. Linked RegionalLead with separate PersonalHomeFacility (facilityA) while managing facilityB
        $this->loginUserWithMfa($regionalLead);
        $regDashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();

        self::assertCount(1, $regDashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_calendar"]'));
        self::assertCount(1, $regDashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_time_tracking"]'));
        self::assertCount(1, $regDashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_reporting"]'));
        self::assertSelectorTextContains('.dashboard-quick-links', 'Mein Kalender');
        self::assertSelectorTextContains('main', 'Ein- & Ausstempeln');

        $regClockHref = $regDashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_time_tracking"]')->attr('href');
        $regCalHref = $regDashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_calendar"]')->attr('href');
        $regTsHref = $regDashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_reporting"]')->attr('href');
        self::assertNotNull($regClockHref);
        self::assertNotNull($regCalHref);
        self::assertNotNull($regTsHref);

        $this->client->followRedirects(true);
        $this->client->request('GET', $regClockHref);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $regCalHref);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $regTsHref);
        self::assertResponseIsSuccessful();
        $this->client->followRedirects(false);
    }

    public function testFix3EntryWeekAndMidWeekExitIntervalOverlapIn2026W53(): void
    {
        $facility = $this->createFacility('Kita KW53 30A', FacilityType::Kita, 2027);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $existingStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Bestand 2026',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
        ));

        // Freeze stale 2026 snapshot containing ONLY existingStaff
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);
        $snap2027 = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snap2027);
        $scopedWriter->saveWeekWithRosterFallback(
            facilityId: $facility->getId(),
            planningYear: 2026,
            week: new WeekScheduleRecord(weekNumber: 53, facilityDayNotices: [], employeeRows: []),
            shouldPersistWeek: true,
            fallbackStaffMembers: [$existingStaff],
            fallbackAutomationConfig: $snap2027->automationConfig,
        );

        // Create 3 new staff members in facility.planningYear = 2027:
        // - entryDate = 2026-12-29 (Tue of 2026-W53: Mon locked, Tue-Sun plannable)
        // - exitDate = 2026-12-30 (Wed of 2026-W53: Mon-Wed plannable, Thu-Sun locked)
        // - entryDate = 2027-01-04 (Mon of 2027-W01: must NOT leak into 2026-W53)
        $entryStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Einstieg 29.12.',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2026-12-29',
        ));
        $midExitStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Austritt 30.12.',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2026-01-01',
            exitDate: '2026-12-30',
        ));
        $nextYearStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Erst 2027-W01',
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            entryDate: '2027-01-04',
        ));

        $leitung = $this->createUser(
            email: 'leitung-kw53-30a@example.test',
            displayName: 'Leitung KW53',
            plainPassword: 'Kw53Password123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var LoadWeekScheduleHandler $loadWeek */
        $loadWeek = static::getContainer()->get(LoadWeekScheduleHandler::class);
        $weekView = $loadWeek->handle(new LoadWeekScheduleQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 53,
            actor: $leitung,
        ));

        $rowsById = [];
        foreach ($weekView->rows as $row) {
            $rowsById[$row->staffId] = $row;
        }

        self::assertArrayHasKey($existingStaff->id->toString(), $rowsById);
        self::assertArrayHasKey($entryStaff->id->toString(), $rowsById);
        self::assertArrayHasKey($midExitStaff->id->toString(), $rowsById);
        self::assertArrayNotHasKey($nextYearStaff->id->toString(), $rowsById);

        // entryDate = 2026-12-29: Mon (1) locked as 'Vor Eintritt', Tue (2) - Sun (7) plannable
        $entryRow = $rowsById[$entryStaff->id->toString()];
        self::assertTrue($entryRow->days[1]->isInactiveDay);
        self::assertSame('Vor Eintritt', $entryRow->days[1]->inactiveReason);
        for ($d = 2; $d <= 7; ++$d) {
            self::assertFalse($entryRow->days[$d]->isInactiveDay, sprintf('Expected day %d to be active for entryDate 2026-12-29.', $d));
        }

        // exitDate = 2026-12-30 (Wed): Mon (1) - Wed (3) plannable, Thu (4) - Sun (7) locked as 'Nach Austritt'
        $exitRow = $rowsById[$midExitStaff->id->toString()];
        for ($d = 1; $d <= 3; ++$d) {
            self::assertFalse($exitRow->days[$d]->isInactiveDay, sprintf('Expected day %d to be active for exitDate 2026-12-30.', $d));
        }
        for ($d = 4; $d <= 7; ++$d) {
            self::assertTrue($exitRow->days[$d]->isInactiveDay, sprintf('Expected day %d to be inactive for exitDate 2026-12-30.', $d));
            self::assertSame('Nach Austritt', $exitRow->days[$d]->inactiveReason);
        }

        // HTTP smoke check on /schedule/2026/53
        $this->client->loginUser($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/53', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Einstieg 29.12.');
        self::assertSelectorTextContains('body', 'Austritt 30.12.');
        self::assertSelectorTextNotContains('body', 'Erst 2027-W01');
    }

    public function testFix5StaffFormThreeDistributionOptionsAndDetachedContractPhasesRoundTrip(): void
    {
        $facility = $this->createFacility('Kita StaffForm 30A', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-staffform-30a@example.test',
            displayName: 'Leitung StaffForm',
            plainPassword: 'StaffFormPass123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        // 1. Create form renders 3-option distribution radio group & detached "Anpassung der Wochenarbeitszeit"
        $createUrl = sprintf('/facilities/%s/staff/new', $facility->getIdString());
        $createCrawler = $this->client->request('GET', $createUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $createCrawler->filter('input[type="radio"][name="default_distribution_mode"]'));
        self::assertCount(2, $createCrawler->filter('input[type="radio"][data-wizard-q="contract-phases"]'));
        self::assertSelectorTextContains('body', 'Anpassung der Wochenarbeitszeit');
        self::assertSelectorTextContains('body', 'Feste Tagesstunden-Pakete an frei waehlbaren Tagen');

        // 2. Submit Option 3 (CustomFlexiblePool: 39.4h with 4x 8.0h + 1x 7.5h = 39.5h -> +0.10h overtime) + detached contract phase
        $csrfCreate = $createCrawler->filter('form input[name="_token"]')->attr('value');
        self::assertNotNull($csrfCreate);

        $this->client->request('POST', $createUrl, [
            '_token' => $csrfCreate,
            'counts_as_qualified_specialist_present' => '1',
            'is_scheduled_in_roster_present' => '1',
            'display_name' => 'Klara Pakete',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.4',
            'default_distribution_mode' => DailyDistributionMode::CustomFlexiblePool->value,
            'default_flexible_pool' => '8, 8, 8, 8, 7.5',
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'is_active' => '1',
            'is_scheduled_in_roster' => '1',
            'contract_phases' => [
                [
                    'valid_from' => '2026-07-01',
                    'valid_to' => '2026-12-31',
                    'weekly_hours' => '30.0',
                    'weekly_work_days' => '5',
                    'distribution_mode' => DailyDistributionMode::Even->value,
                    'flexible_pool' => '',
                ],
            ],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->entityManager->clear();
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        self::assertCount(1, $snapshot->staffMembers);
        $created = $snapshot->staffMembers[0];

        self::assertSame(DailyDistributionMode::CustomFlexiblePool, $created->defaultDistributionMode);
        self::assertSame([8.0, 8.0, 8.0, 8.0, 7.5], $created->defaultFlexibleDailyHourPool);
        self::assertSame(39.4, $created->weeklyHours);
        self::assertCount(1, $created->contractPhases);
        self::assertSame('2026-07-01', $created->contractPhases[0]->validFrom);
        self::assertSame(30.0, $created->contractPhases[0]->weeklyHours);

        // Verify StaffEmploymentResolver & StaffExtendedProfileCodec round-trip
        $employmentResolver = new StaffEmploymentResolver();
        $baseContract = $employmentResolver->resolveContractForDate($created, new \DateTimeImmutable('2026-03-10'));
        self::assertFalse($baseContract->fromPhase);
        self::assertSame(DailyDistributionMode::CustomFlexiblePool, $baseContract->distributionMode);
        self::assertSame([8.0, 8.0, 8.0, 8.0, 7.5], $baseContract->flexibleDailyHourPool);
        self::assertSame(39.4, $baseContract->weeklyHours);

        $phaseContract = $employmentResolver->resolveContractForDate($created, new \DateTimeImmutable('2026-08-10'));
        self::assertTrue($phaseContract->fromPhase);
        self::assertSame(DailyDistributionMode::Even, $phaseContract->distributionMode);
        self::assertSame(30.0, $phaseContract->weeklyHours);

        $decoded = StaffExtendedProfileCodec::decodeExtendedProfile(StaffExtendedProfileCodec::encodeExtendedProfile($created));
        self::assertSame(DailyDistributionMode::CustomFlexiblePool, $decoded['defaultDistributionMode']);
        self::assertSame([8.0, 8.0, 8.0, 8.0, 7.5], $decoded['defaultFlexibleDailyHourPool']);

        // 3. Edit form renders Option 3 checked, pool prefilled, and detached "Anpassung der Wochenarbeitszeit (1)"
        $editUrl = sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $created->id->toString());
        $editCrawler = $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $editCrawler->filter('input[type="radio"][name="default_distribution_mode"]'));
        self::assertCount(1, $editCrawler->filter('input[type="radio"][name="default_distribution_mode"][value="custom_flexible_pool"][checked]'));
        self::assertSame('8, 8, 8, 8, 7.5', $editCrawler->filter('#staff-edit-default-flexible-pool')->attr('value'));
        self::assertSelectorTextContains('body', 'Anpassung der Wochenarbeitszeit (zeitlich befristete Vertragsphasen) (1)');

        // 4. Edit to Option 2 (CustomFixed) and verify persistence
        $csrfEdit = $editCrawler->filter('form input[name="_token"]')->attr('value');
        self::assertNotNull($csrfEdit);
        $this->client->request('POST', $editUrl, [
            '_token' => $csrfEdit,
            'counts_as_qualified_specialist_present' => '1',
            'is_scheduled_in_roster_present' => '1',
            'display_name' => 'Klara Pakete',
            'weekly_work_days' => '5',
            'weekly_hours' => '32.0',
            'default_distribution_mode' => DailyDistributionMode::CustomFixed->value,
            'default_fixed_weekday_hours' => [1 => '6', 2 => '6', 3 => '6', 4 => '6', 5 => '8'],
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'is_active' => '1',
            'is_scheduled_in_roster' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->entityManager->clear();
        $afterFixed = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterFixed);
        self::assertSame(DailyDistributionMode::CustomFixed, $afterFixed->staffMembers[0]->defaultDistributionMode);
        self::assertSame([1 => 6.0, 2 => 6.0, 3 => 6.0, 4 => 6.0, 5 => 8.0], $afterFixed->staffMembers[0]->defaultFixedWeekdayHours);
        self::assertSame([], $afterFixed->staffMembers[0]->defaultFlexibleDailyHourPool);

        // 5. Reject grossly mismatched CustomFlexiblePool (30.0h vs 39.4h)
        $editCrawler2 = $this->client->request('GET', $editUrl);
        $csrfEdit2 = $editCrawler2->filter('form input[name="_token"]')->attr('value');
        self::assertNotNull($csrfEdit2);
        $this->client->request('POST', $editUrl, [
            '_token' => $csrfEdit2,
            'counts_as_qualified_specialist_present' => '1',
            'is_scheduled_in_roster_present' => '1',
            'display_name' => 'Klara Pakete',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.4',
            'default_distribution_mode' => DailyDistributionMode::CustomFlexiblePool->value,
            'default_flexible_pool' => '6, 6, 6, 6, 6',
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'is_active' => '1',
            'is_scheduled_in_roster' => '1',
        ]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-staff-server-error]');
    }

    /**
     * @return list<string>
     */
    private static function extractOptionTexts(Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->each(static fn (Crawler $node): string => trim($node->text()));
    }
}
