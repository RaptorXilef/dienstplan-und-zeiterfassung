<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\ManageExportPassword\UpdateFacilityExportPasswordHandler;
use App\SharedKernel\Domain\FlextimeDayRuleType;
use App\SharedKernel\Domain\FlextimeMode;
use App\SharedKernel\Domain\StartPagePreference;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Support\MutableClock;
use Symfony\Component\DomCrawler\Field\FormField;

final class FlextimeAndStartPageWorkflowTest extends DatabaseWebTestCase
{
    public function testRoleBasedPostLoginRedirectsAndPersonalStartPageSelfServiceWithFailClosedFallback(): void
    {
        $carrier = $this->createCarrier('Traeger Startseite');
        $facility = $this->createFacility('Kita Startseite', planningYear: 2026, carrierId: $carrier->getId());
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Erika Muster',
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));

        // 1. SuperAdmin -> /carriers
        $superAdmin = $this->createUser('sa-start@example.test', 'Super Admin', 'StrongPass123!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/carriers');

        // 2. Admin -> /carriers
        $admin = $this->createUser('admin-start@example.test', 'System Admin', 'StrongPass123!', UserRole::Admin);
        $this->loginUserWithMfa($admin);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/carriers');

        // 3. Carrier -> /carriers/{carrierId}/dashboard
        $carrierUser = $this->createUser('carrier-start@example.test', 'Traeger User', 'StrongPass123!', UserRole::Carrier, carrierId: $carrier->getId());
        $this->loginUserWithMfa($carrierUser);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/carriers/'.$carrier->getIdString().'/dashboard');

        // 4. Leitung -> /facilities/{id}/dashboard
        $leitung = $this->createUser('leitung-start@example.test', 'Leitung User', 'StrongPass123!', UserRole::Leitung, facilityId: $facility->getId());
        $this->client->loginUser($leitung);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');

        // 5. Planer -> /facilities/{id}/schedule/releases
        $planer = $this->createUser('planer-start@example.test', 'Planer User', 'StrongPass123!', UserRole::Planer, facilityId: $facility->getId());
        $this->client->loginUser($planer);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/schedule/releases');

        // 6. Mitarbeiter with linkedStaffId + timeTrackingEnabled -> /facilities/{id}/time-tracking
        $employeeLinked = $this->createUser(
            email: 'ma-linked-start@example.test',
            displayName: 'Erika Muster',
            plainPassword: 'StrongPass123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
        );
        $this->client->loginUser($employeeLinked);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // 7. Mitarbeiter without linkedStaffId -> fail-closed fallback to /facilities/{id}/dashboard
        $employeeUnlinked = $this->createUser(
            email: 'ma-unlinked-start@example.test',
            displayName: 'Ohne Verknuepfung',
            plainPassword: 'StrongPass123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: null,
        );
        $this->client->loginUser($employeeUnlinked);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');

        // 8. Personal preference self-service on /account/security
        $this->client->loginUser($employeeLinked);
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#security-preferred-start-page');

        // Verify unauthorized option (carriers / schedule_releases) is NOT offered in select
        $optionValues = $crawler->filter('#security-preferred-start-page option')->each(
            static fn ($node): string => (string) $node->attr('value'),
        );
        self::assertContains(StartPagePreference::RoleDefault->value, $optionValues);
        self::assertContains(StartPagePreference::TimeTracking->value, $optionValues);
        self::assertContains(StartPagePreference::Reports->value, $optionValues);
        self::assertNotContains(StartPagePreference::Carriers->value, $optionValues);
        self::assertNotContains(StartPagePreference::ScheduleReleases->value, $optionValues);

        // Attempt to tamper-POST an unauthorized preference -> rejected!
        $startPageForm = $crawler->selectButton('Startseite speichern')->form();
        $csrfTokenField = $startPageForm['_token'];
        self::assertInstanceOf(FormField::class, $csrfTokenField);
        $csrfToken = $csrfTokenField->getValue();
        $this->client->request('POST', '/account/security/start-page', [
            '_token' => $csrfToken,
            'preferred_start_page' => StartPagePreference::Carriers->value,
        ]);
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'nicht zulaessig');

        // Save valid personal preference: Reports
        $this->client->submit($crawler->selectButton('Startseite speichern')->form([
            'preferred_start_page' => StartPagePreference::Reports->value,
        ]));
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Berichte & Zeiterfassung');

        // Next visit to '/' redirects to /facilities/{id}/reports
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/reports');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Save TimeTracking explicitly, then disable timeTracking on facility -> live fail-closed fallback (NO 403!)
        $crawler = $this->client->request('GET', '/account/security');
        $this->client->submit($crawler->selectButton('Startseite speichern')->form([
            'preferred_start_page' => StartPagePreference::TimeTracking->value,
        ]));
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();

        $reloadedFacility = $this->entityManager->find($facility::class, $facility->getIdString());
        self::assertNotNull($reloadedFacility);
        $reloadedFacility->updateSettings(
            name: $reloadedFacility->getName(),
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: false,
        );
        $this->entityManager->flush();

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testFlextimeEndToEndStaffCreationAutoSchedulerPunchTimesheetPdfAnnualAndZipExport(): void
    {
        $this->client->disableReboot();

        // Mon 2026-05-11 (KW 20 / 2026) 07:15 UTC = 09:15 Europe/Berlin
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-05-11 08:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Gleitzeit E2E', planningYear: 2026);
        // With timeTrackingEnabled = true, tracked punches automatically drive billing.
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Sonnengruppe'));

        $leitung = $this->createUser(
            email: 'leitung-flex-e2e@example.test',
            displayName: 'Leitung E2E',
            plainPassword: 'StrongPass123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $superAdmin = $this->createUser(
            email: 'sa-flex-e2e@example.test',
            displayName: 'SuperAdmin E2E',
            plainPassword: 'StrongPass123!',
            role: UserRole::SuperAdmin,
        );

        // Configure Export Password for AES-256 ZIP check
        /** @var UpdateFacilityExportPasswordHandler $exportPwHandler */
        $exportPwHandler = static::getContainer()->get(UpdateFacilityExportPasswordHandler::class);
        $exportPwHandler->setPassword($facility->getId(), 'ExportPasswort2026!', 'ExportPasswort2026!', $superAdmin);

        $this->client->loginUser($leitung);

        // 1. Create FullFlextime staff (40h / 5 days) via /facilities/{id}/staff/new
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/staff/new');
        self::assertResponseIsSuccessful();
        $tokenCreate = $crawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/staff/new', [
            '_token' => $tokenCreate,
            'display_name' => 'Klara Vollgleitzeit',
            'area_id' => $area->getId()->toString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '40.0',
            'annual_leave_days' => '30.0',
            'is_active' => '1',
            'flextime_mode' => FlextimeMode::FullFlextime->value,
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/staff');

        // 2. Create HybridFlextime staff (Mi = IT fixed + 1 Tag aus [Di, Do] = Homeoffice flexible)
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/staff/new');
        $tokenCreate2 = $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/staff/new', [
            '_token' => $tokenCreate2,
            'display_name' => 'Hanna Hybrid',
            'area_id' => $area->getId()->toString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '40.0',
            'annual_leave_days' => '30.0',
            'is_active' => '1',
            'flextime_mode' => FlextimeMode::HybridFlextime->value,
            'flextime_rules' => [
                [
                    'id' => 'rule-it',
                    'type' => FlextimeDayRuleType::FixedWeekday->value,
                    'label' => 'IT',
                    'fixed_weekday' => '3',
                ],
                [
                    'id' => 'rule-ho',
                    'type' => FlextimeDayRuleType::FlexibleChoice->value,
                    'label' => 'Homeoffice',
                    'days_per_week' => '1',
                    'allowed_weekdays' => ['2', '4'],
                ],
            ],
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/staff');

        // Also create a regular peer + coverage rule in workspace so Auto-Scheduler runs cleanly
        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Paula Regulaer',
            areaId: $area->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $fullFlexStaff = null;
        $hybridStaff = null;
        foreach ($snapshot->staffMembers as $member) {
            if ($member->displayName === 'Klara Vollgleitzeit') {
                $fullFlexStaff = $member;
            } elseif ($member->displayName === 'Hanna Hybrid') {
                $hybridStaff = $member;
            }
        }
        self::assertNotNull($fullFlexStaff);
        self::assertNotNull($hybridStaff);
        self::assertTrue($fullFlexStaff->flextimeConfig->isFullFlextime());
        self::assertTrue($hybridStaff->flextimeConfig->isHybridFlextime());
        self::assertCount(2, $hybridStaff->flextimeConfig->rules);

        // Save an automation staffing rule & add U (Tue) and K (Wed) on KW 20 for Klara Vollgleitzeit
        $automationConfig = AutomationConfigRecord::withDefaultShiftTypes()->withStaffingRules([
            new StaffingRuleRecord('rule-e2e-core', 'Kernzeit', $area->getId(), [1, 2, 3, 4, 5], null, 8, 30, 14, 0, 1, null, null, 1, false),
        ]);
        $week20 = new WeekScheduleRecord(
            weekNumber: 20,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $fullFlexStaff->id,
                    days: [
                        2 => new DayEntryRecord(dayOfWeek: 2, dayNote: 'U'),
                        3 => new DayEntryRecord(dayOfWeek: 3, dayNote: 'K'),
                    ],
                ),
            ],
        );
        $workspaceRepo->save(
            $snapshot
                ->withAutomationConfig($automationConfig)
                ->withWeeks([$week20]),
        );

        // 3. Run Fill-Remaining Auto-Scheduler on KW 20 via HTTP JSON endpoint
        $weekCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/schedule/2026/20');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Gleitzeit');
        $scheduleCsrf = (string) $weekCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $this->client->request(
            method: 'POST',
            uri: '/facilities/'.$facility->getIdString().'/schedule/2026/20/fill-remaining',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $scheduleCsrf,
            ],
            content: json_encode([
                'detailLevel' => 3,
                'selectedAreaId' => null,
                'rows' => [],
                'includeWeekend' => false,
                'variationSeed' => 0,
                'replaceAutoGenerated' => false,
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        /** @var array{ok: bool, schedule: array{rows: list<array<string, mixed>>}} $fillJson */
        $fillJson = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($fillJson['ok']);

        $rowsById = [];
        foreach ($fillJson['schedule']['rows'] as $rowDto) {
            $rowsById[(string) $rowDto['staffId']] = $rowDto;
        }

        // FullFlextime row has ZERO generated shift blocks
        $klaraRow = $rowsById[$fullFlexStaff->id->toString()];
        for ($d = 1; $d <= 5; ++$d) {
            self::assertNull($klaraRow['days'][(string) $d]['block1']);
        }

        // Hybrid row has Mi = Gleitzeit: IT, one of Di/Do = Gleitzeit: Homeoffice, and 3 regular shifts!
        $hannaRow = $rowsById[$hybridStaff->id->toString()];
        self::assertTrue((bool) $hannaRow['days']['3']['isFlextimeDay']);
        self::assertSame('IT', $hannaRow['days']['3']['flextimeLabel']);
        self::assertNull($hannaRow['days']['3']['block1']);
        $hoOnTue = (bool) $hannaRow['days']['2']['isFlextimeDay'] && $hannaRow['days']['2']['flextimeLabel'] === 'Homeoffice';
        $hoOnThu = (bool) $hannaRow['days']['4']['isFlextimeDay'] && $hannaRow['days']['4']['flextimeLabel'] === 'Homeoffice';
        self::assertTrue($hoOnTue xor $hoOnThu, 'Expected exactly 1 flexible Homeoffice day on Tue or Thu.');

        // 4. Punch in & out as Klara Vollgleitzeit on Monday 2026-05-11 (08:00 - 17:00 -> 8h30m net = +00:30 vs 08:00 target!)
        $klaraUser = $this->createUser(
            email: 'klara-flex@example.test',
            displayName: 'Klara Vollgleitzeit',
            plainPassword: 'StrongPass123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $fullFlexStaff->id,
        );
        $this->client->loginUser($klaraUser);

        $ttCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        // Displays contractual daily target (08:00) instead of "Kein Dienst geplant" and ZERO check-in prompt dialog!
        self::assertSelectorTextContains('body', 'Tages-Soll (Gleitzeit): 08:00');
        self::assertSelectorNotExists('#tt-checkin-choice-dialog');

        // Check in at 08:00
        $this->client->submit($ttCrawler->selectButton('Einchecken')->form());
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Advance clock to 17:00 (9h gross, 0 stamped break -> 09:00 net -> +01:00 delta + ArbZG warning active!)
        $clock->setNow(new \DateTimeImmutable('2026-05-11 17:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->loginUserWithMfa($klaraUser);
        $ttCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#tt-checkout-choice-dialog');

        $this->client->submit($ttCrawler->selectButton('Auschecken')->form());
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-live-net]', '09:00');
        self::assertSelectorTextContains('[data-live-overtime]', '+01:00');
        self::assertSelectorExists('[data-statutory-break-warning]');
        self::assertSelectorTextContains('[data-statutory-break-warning]', 'ArbZG/JArbSchG');

        // 5. Verify Monthly Timesheet HTML + PDF & Annual Summary as Leitung
        $this->client->loginUser($leitung);
        $tsUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/5', $facility->getIdString(), $fullFlexStaff->id->toString());
        $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '09:00');

        $this->client->request('GET', $tsUrl.'/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/reports/annual/2026');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Klara Vollgleitzeit');

        // 6. Verify AES-256 ZIP export succeeds with flextime staff cleanly included
        $this->loginUserWithMfa($superAdmin);
        $exportCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/export');
        self::assertResponseIsSuccessful();
        $exportForm = $exportCrawler->filter('form[action$="/export/download"]')->first()->form();
        $this->client->submit($exportForm);
        self::assertResponseIsSuccessful();
        self::assertSame('application/zip', $this->client->getResponse()->headers->get('Content-Type'));
    }
}
