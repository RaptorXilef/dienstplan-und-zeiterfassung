<?php

declare(strict_types=1);

namespace App\Tests\Functional\Facility;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Minutes;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeResult;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\HttpFoundation\Response;

final class Phase26BWorkflowTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testTimeOnlyStaffExcludesFromRosterWhileKeepingTimeTrackingTimesheetAndRequestsActive(): void
    {
        $this->setClock('2026-02-09 09:00:00'); // Monday KW 7

        $carrier = $this->createCarrier('Traeger Zeitmodus');
        $facility = $this->createFacility('Kita Zeitmodus', FacilityType::Kita, 2026, $carrier->getId());
        $this->enableTimeTracking($facility->getId());
        $areaId = $this->createArea($facility->getId(), 'Krippe');

        $leitung = $this->createUser(
            email: 'leitung.zeitmodus@example.test',
            displayName: 'Leitung Zeitmodus',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        // Create a normal roster staff member AND a time-only staff member via UI POST
        $rosterStaff = $this->createStaff($facility->getId(), 'Clara Dienstplan', $areaId, true);

        $this->loginUserWithMfa($leitung);
        $createCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $csrf = (string) $createCrawler->filter('form input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facility->getIdString()), [
            '_token' => $csrf,
            'counts_as_qualified_specialist_present' => '1',
            'is_scheduled_in_roster_present' => '1',
            // omit is_scheduled_in_roster -> unchecked => false (time-only!)
            'display_name' => 'Dieter Nurzeit',
            'area_id' => $areaId->toString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0.0',
            'regeneration_days' => '0.0',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $timeOnlyStaff = null;
        foreach ($snapshot->staffMembers as $member) {
            if ($member->displayName === 'Dieter Nurzeit') {
                $timeOnlyStaff = $member;
                break;
            }
        }
        self::assertNotNull($timeOnlyStaff);
        self::assertFalse($timeOnlyStaff->isScheduledInRoster);

        // 1. Staff list shows subtle "Nur Zeiterfassung" badge
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dieter Nurzeit', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Nur Zeiterfassung', (string) $this->client->getResponse()->getContent());

        // 2. Weekly schedule matrix & Regel-Studio exclude Dieter Nurzeit, include Clara Dienstplan
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/7', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $scheduleHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($rosterStaff->displayName, $scheduleHtml);
        self::assertStringNotContainsString('Dieter Nurzeit', $scheduleHtml);

        $this->client->request('GET', sprintf('/facilities/%s/automation', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $automationHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($rosterStaff->displayName, $automationHtml);
        self::assertStringNotContainsString('Dieter Nurzeit', $automationHtml);

        // 3. Employee login as Dieter Nurzeit: Mein Dienstplan & Meine Woche hidden, but Stempeluhr + Monatsbogen + Antraege work 100%!
        $timeOnlyUser = $this->createUser(
            email: 'dieter.nurzeit@example.test',
            displayName: 'Dieter Nurzeit',
            plainPassword: 'DieterPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $timeOnlyStaff->id,
        );

        $this->client->loginUser($timeOnlyUser);
        $dashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $dashHtml = (string) $this->client->getResponse()->getContent();
        self::assertSame(0, $dashCrawler->filter('[data-employee-week-strip]')->count());
        self::assertStringNotContainsString('Mein Dienstplan', $dashHtml);
        self::assertStringContainsString('Ein- &amp; Ausstempeln', $dashHtml);

        // Live punching works
        $clockCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $clockCsrf = (string) $clockCrawler->filter('form[action$="/time-tracking/punch"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/time-tracking/punch', $facility->getIdString()), [
            '_token' => $clockCsrf,
            'action' => 'clock_in',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/time-tracking', $facility->getIdString()));

        // Monthly timesheet & absence requests hub work
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/2', $facility->getIdString(), $timeOnlyStaff->id->toString()));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', sprintf('/facilities/%s/requests', $facility->getIdString()));
        self::assertResponseIsSuccessful();
    }

    public function testCarrierWideStaffLinkingEnforcesSameCarrierAndStrictSelfServiceOnlyBoundaryOnHomeFacility(): void
    {
        $this->setClock('2026-02-09 09:00:00');

        $carrier1 = $this->createCarrier('Traeger Eins');
        $carrier2 = $this->createCarrier('Traeger Zwei');

        $facA = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, $carrier1->getId());
        $facB = $this->createFacility('Regionalbuero Beta', FacilityType::Kita, 2026, $carrier1->getId());
        $facForeign = $this->createFacility('Kita Fremd', FacilityType::Kita, 2026, $carrier2->getId());

        $this->enableTimeTracking($facA->getId());
        $this->enableTimeTracking($facB->getId());

        $staffInB = $this->createStaff($facB->getId(), 'Lisa Buero', null, true);
        $otherStaffInB = $this->createStaff($facB->getId(), 'Kollege Beta', null, true);
        $staffInForeign = $this->createStaff($facForeign->getId(), 'Fremd Person', null, true);

        $carrierAdmin = $this->createUser(
            email: 'carrier1.admin@example.test',
            displayName: 'Traeger Eins Admin',
            plainPassword: 'CarrierPassword123!',
            role: UserRole::Carrier,
            carrierId: $carrier1->getId(),
        );

        // 1. Cross-carrier linking MUST be rejected with 403 Forbidden!
        $this->loginUserWithMfa($carrierAdmin);
        $usersCrawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $createUserCsrf = (string) $usersCrawler->filter('form[action="/accounts/create"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/accounts/create', [
            '_token' => $createUserCsrf,
            'role' => UserRole::Leitung->value,
            'facility_id' => $facA->getIdString(),
            'linked_staff_id' => $staffInForeign->id->toString(),
            'display_name' => 'Illegale Kreuzverknuepfung',
            'email' => 'illegal.link@example.test',
            'password' => 'StrongPassword123!',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. Same-carrier cross-facility linking (ROLE_LEITUNG of A linked to staff in Regionalbuero B) SUCCEEDS!
        $this->client->request('POST', '/accounts/create', [
            '_token' => $createUserCsrf,
            'role' => UserRole::Leitung->value,
            'facility_id' => $facA->getIdString(),
            'linked_staff_id' => $staffInB->id->toString(),
            'display_name' => 'Lisa CrossLeitung',
            'email' => 'lisa.cross@example.test',
            'password' => 'StrongPassword123!',
        ]);
        self::assertResponseRedirects('/accounts?facility='.$facA->getIdString());

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $lisa = $userRepo->findByEmail('lisa.cross@example.test');
        self::assertNotNull($lisa);
        self::assertSame($facA->getIdString(), $lisa->getFacilityIdString());
        self::assertSame($staffInB->id->toString(), $lisa->getLinkedStaffIdString());

        // Verify StaffHomeFacilityLookup resolves Facility B with memoization
        /** @var StaffHomeFacilityLookupInterface $homeLookup */
        $homeLookup = static::getContainer()->get(StaffHomeFacilityLookupInterface::class);
        $homeInfo = $homeLookup->findByStaffId($staffInB->id);
        self::assertNotNull($homeInfo);
        self::assertSame($facB->getIdString(), $homeInfo->facilityId->toString());

        // 3. Login as Lisa (ROLE_LEITUNG of A, linked to staff in B)
        $this->loginUserWithMfa($lisa);

        // On Facility A dashboard: Block 1 "Mein Bereich" targets Home Facility B!
        $dashACrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        $selfServiceLinks = $dashACrawler->filter('nav.app-sidebar-nav [data-nav-group="self_service"] a.app-sidebar-link')->each(
            static fn ($node): string => (string) $node->attr('href'),
        );
        self::assertNotEmpty($selfServiceLinks);
        foreach ($selfServiceLinks as $href) {
            self::assertStringContainsString($facB->getIdString(), $href, 'Block 1 Mein Bereich MUST target Home Facility B!');
        }

        // Personal self-service routes on Home Facility B MUST succeed (200)
        $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facB->getIdString()));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/2', $facB->getIdString(), $staffInB->id->toString()));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/requests', $facB->getIdString()));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facB->getIdString()));
        self::assertResponseIsSuccessful();
        $dashBHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Lisa Buero', $dashBHtml);
        // Must NOT render management cockpit on Facility B!
        self::assertStringNotContainsString('data-live-presence-card', $dashBHtml);

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/7?view=personal&staff=%s', $facB->getIdString(), $staffInB->id->toString()));
        self::assertResponseIsSuccessful();

        // Management & sensitive routes on Home Facility B MUST return 403 Forbidden!
        $forbiddenRoutesOnB = [
            sprintf('/facilities/%s/staff', $facB->getIdString()),
            sprintf('/facilities/%s/settings', $facB->getIdString()),
            sprintf('/facilities/%s/time-tracking/overview', $facB->getIdString()),
            sprintf('/facilities/%s/reports/timesheet/bulk/2026/2', $facB->getIdString()),
            sprintf('/facilities/%s/reports/timesheet/%s/2026/2', $facB->getIdString(), $otherStaffInB->id->toString()),
            sprintf('/facilities/%s/schedule/2026/7', $facB->getIdString()),
        ];

        foreach ($forbiddenRoutesOnB as $route) {
            $this->client->request('GET', $route);
            self::assertResponseStatusCodeSame(
                Response::HTTP_FORBIDDEN,
                sprintf('Cross-facility linked Leitung must get 403 on management route %s of Home Facility B.', $route),
            );
        }
    }

    public function testEmployeesCanViewLivePresenceOptInIsStrictlyPresentOnlyAndDsgvoSafe(): void
    {
        $this->setClock('2026-02-09 10:00:00'); // Monday KW 7

        $carrier = $this->createCarrier('Traeger Anwesenheit');
        $facility = $this->createFacility('Kita Anwesenheit', FacilityType::Kita, 2026, $carrier->getId());
        $this->enableTimeTracking($facility->getId());
        $areaId = $this->createArea($facility->getId(), 'Elementar');

        $presentStaff = $this->createStaff($facility->getId(), 'Anna Anwesend', $areaId, true);
        $sickStaff = $this->createStaff($facility->getId(), 'Kurt Krank', $areaId, true);
        $plannedStaff = $this->createStaff($facility->getId(), 'Paula Geplant', $areaId, true);

        // Add sick note for Kurt Krank and planned shift for Paula Geplant on Monday KW 7
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snap = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap);
        $workspaceRepo->save($snap->withWeeks([
            new WeekScheduleRecord(
                weekNumber: 7,
                employeeRows: [
                    new EmployeeWeekRecord($sickStaff->id, [1 => new DayEntryRecord(1, null, null, 'KA')]),
                    new EmployeeWeekRecord($plannedStaff->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0))]),
                ],
            ),
        ]));

        // Clock in Anna Anwesend today
        /** @var TimeRecordRepositoryInterface $timeRepo */
        $timeRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $tz = new \DateTimeZone('Europe/Berlin');
        $clockInAt = new \DateTimeImmutable('2026-02-09 08:15:00', $tz);
        $record = new TimeRecordEntity(
            id: '019b7777-0000-7000-8000-000000000001',
            facilityId: $facility->getId(),
            staffId: $presentStaff->id,
            workDate: new \DateTimeImmutable('2026-02-09', $tz),
            now: $clockInAt,
        );
        $record->applyPunchTransition(
            newState: new PunchState(
                status: PunchSessionStatus::Working,
                segments: [new TimeInterval($clockInAt, null)],
                breaks: [],
            ),
            calculation: new TrackedWorkTimeResult(
                grossMinutes: Minutes::zero(),
                stampedBreakMinutes: Minutes::zero(),
                statutoryBreakMinutes: Minutes::zero(),
                effectiveBreakMinutes: Minutes::zero(),
                statutoryBreakTopUpMinutes: Minutes::zero(),
                netMinutes: Minutes::zero(),
            ),
            now: $clockInAt,
        );
        $timeRepo->save($record);

        $employee = $this->createUser(
            email: 'paula.emp@example.test',
            displayName: 'Paula Geplant',
            plainPassword: 'PaulaPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $plannedStaff->id,
        );

        // 1. Default (employees_can_view_live_presence = false): employee sees NO presence card!
        $this->client->loginUser($employee);
        $crawlerOff = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawlerOff->filter('[data-employee-live-presence-card]')->count());

        // 2. Enable opt-in via Facility Settings POST
        $leitung = $this->createUser(
            email: 'leitung.presence@example.test',
            displayName: 'Leitung Presence',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $settingsCsrf = (string) $settingsCrawler->filter('#facility-settings-form input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/settings', $facility->getIdString()), [
            '_token' => $settingsCsrf,
            'name' => $facility->getName(),
            'type' => FacilityType::Kita->value,
            'planning_year' => '2026',
            'break_calculation_mode' => 'minute_exact',
            'default_view_detail_level' => '3',
            'time_tracking_enabled' => '1',
            'employees_can_view_team_schedule_present' => '1',
            'employees_can_view_team_schedule' => '1',
            'employees_can_view_live_presence_present' => '1',
            'employees_can_view_live_presence' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings', $facility->getIdString()));

        // 3. Employee now sees ONLY currently present Anna Anwesend - ZERO sick/absent/planned leakage!
        $this->client->loginUser($employee);
        $crawlerOn = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $card = $crawlerOn->filter('[data-employee-live-presence-card]');
        self::assertSame(1, $card->count());
        $cardText = $card->text();
        self::assertStringContainsString('Anna Anwesend', $cardText);
        self::assertStringNotContainsString('Kurt Krank', $cardText);
        self::assertStringNotContainsString('Paula Geplant', $cardText);
        self::assertStringNotContainsString('Abwesend', $cardText);
        self::assertStringNotContainsString('KA', $cardText);
    }

    public function testClusterAUxReorderDeclutteredCarriersSubnavAndDialogs(): void
    {
        $carrier = $this->createCarrier('Traeger ClusterA');
        $facility = $this->createFacility('Kita ClusterA', FacilityType::Kita, 2026, $carrier->getId());
        $this->enableTimeTracking($facility->getId());

        $area1 = $this->createArea($facility->getId(), 'Krippe');
        $area2 = $this->createArea($facility->getId(), 'Elementar');
        $staff1 = $this->createStaff($facility->getId(), 'Berta Eins', $area1, true);
        $staff2 = $this->createStaff($facility->getId(), 'Anton Zwei', $area2, true);

        $admin = $this->createUser(
            email: 'admin.clustera@example.test',
            displayName: 'Admin ClusterA',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $this->loginUserWithMfa($admin);

        // 1. /facilities shows Kiosk AND Einstellungen simultaneously; standalone Freigabekette button is deduplicated into Settings
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        $facIndexHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Kiosk', $facIndexHtml);
        self::assertStringContainsString('Einstellungen', $facIndexHtml);
        self::assertStringNotContainsString('Freigabekette', $facIndexHtml);

        // 2. /carriers is decluttered (list at top, create/assign in dialogs, action popover) + subnav on carrier pages
        $carriersCrawler = $this->client->request('GET', '/carriers');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $carriersCrawler->filter('[data-carriers-list-card]')->count());
        self::assertSame(1, $carriersCrawler->filter('dialog#dialog-create-carrier')->count());
        self::assertSame(1, $carriersCrawler->filter('dialog#dialog-assign-facility')->count());
        self::assertGreaterThanOrEqual(1, $carriersCrawler->filter('details.action-popover')->count());
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', (string) $this->client->getResponse()->getContent());

        foreach ([
            sprintf('/carriers/%s/branding', $carrier->getIdString()),
            sprintf('/carriers/%s/terminology', $carrier->getIdString()),
            sprintf('/carriers/%s/ees-settings', $carrier->getIdString()),
            sprintf('/carriers/%s/export-password', $carrier->getIdString()),
            sprintf('/carriers/%s/schedule-codes', $carrier->getIdString()),
        ] as $carrierSubpage) {
            $subCrawler = $this->client->request('GET', $carrierSubpage);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $subCrawler->filter('nav.carrier-subnav')->count(), 'Missing carrier sub-nav on '.$carrierSubpage);
        }

        // 3. Settings page has area reorder buttons, area delete dialog, separate Kataloge & Export-Passwort tabs, and Team-Stempelzeiten sidebar label
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(1, $settingsCrawler->filter('#facility-tab-btn-export-password')->count());
        self::assertSame(1, $settingsCrawler->filter(sprintf('dialog#delete-area-dialog-%s', $area1->toString()))->count());
        self::assertSame(1, $settingsCrawler->filter('select#settings-detail-level')->count());
        self::assertStringContainsString('Team-Stempelzeiten', (string) $this->client->getResponse()->getContent());

        $areaReorderForm = $settingsCrawler->filter(sprintf('form[action="/facilities/%s/areas/reorder"]', $facility->getIdString()))->eq(1);
        self::assertCount(1, $areaReorderForm);
        $areaReorderToken = (string) $areaReorderForm->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/areas/reorder', $facility->getIdString()), [
            '_token' => $areaReorderToken,
            'area_ids' => [$area2->toString(), $area1->toString()],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#tab-bereiche', $facility->getIdString()));

        // 4. Staff list has client filter, Mehrzeit-Gutschriften link, reorder buttons, and shared deactivate dialog
        $staffCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame(1, $staffCrawler->filter('[data-staff-filter-search]')->count());
        self::assertSame(1, $staffCrawler->filter('dialog#deactivate-staff-dialog')->count());
        $deactivateTrigger = $staffCrawler->filter(sprintf(
            'button[data-row-dialog-target="deactivate-staff-dialog"][data-row-action$="/staff/%s/toggle-active"]',
            $staff1->id->toString(),
        ));
        self::assertSame(1, $deactivateTrigger->count());
        self::assertNotSame('', (string) $deactivateTrigger->attr('data-row-csrf'));
        self::assertStringContainsString('Mehrzeit-Gutschriften', (string) $this->client->getResponse()->getContent());

        $staffReorderForm = $staffCrawler->filter(sprintf('form[action="/facilities/%s/staff/reorder"]', $facility->getIdString()))->first();
        self::assertCount(1, $staffReorderForm);
        $staffReorderToken = (string) $staffReorderForm->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/staff/reorder', $facility->getIdString()), [
            '_token' => $staffReorderToken,
            'staff_ids' => [$staff2->id->toString(), $staff1->id->toString()],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));
    }

    private function enableTimeTracking(FacilityId $facilityId): void
    {
        /** @var FacilityRepositoryInterface $repo */
        $repo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facility = $repo->findById($facilityId);
        self::assertNotNull($facility);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $repo->save($facility);
    }

    private function createArea(FacilityId $facilityId, string $name): AreaId
    {
        /** @var CreateAreaHandler $handler */
        $handler = static::getContainer()->get(CreateAreaHandler::class);

        return $handler->handle(new CreateAreaCommand($facilityId, $name))->getId();
    }

    private function createStaff(FacilityId $facilityId, string $name, ?AreaId $areaId, bool $isScheduledInRoster): StaffMemberRecord
    {
        /** @var CreateStaffMemberHandler $handler */
        $handler = static::getContainer()->get(CreateStaffMemberHandler::class);

        return $handler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityId,
            displayName: $name,
            areaId: $areaId,
            isScheduledInRoster: $isScheduledInRoster,
        ));
    }

    private function setClock(string $dateTimeBerlin): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable($dateTimeBerlin, new \DateTimeZone('Europe/Berlin')));
    }
}
