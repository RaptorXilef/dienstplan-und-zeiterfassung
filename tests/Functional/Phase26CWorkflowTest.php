<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeResult;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\Uid\Uuid;

final class Phase26CWorkflowTest extends DatabaseWebTestCase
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

    public function testKioskPinSetupRedirectsToKioskPunchAndPreservesHardFirewall(): void
    {
        $this->setClock('2027-03-16 08:00:00');

        $carrier = $this->createCarrier('Traeger Kiosk 26C');
        $facility = $this->createFacility('Kita Kiosk 26C', FacilityType::Kita, 2027, $carrier->getId());
        $this->enableTimeTracking($facility->getId());
        $areaId = $this->createArea($facility->getId(), 'Sonne');
        $staff = $this->createStaff($facility->getId(), 'Mina Kiosk', $areaId);

        $user = $this->createUser(
            email: 'mina.kiosk@example.test',
            displayName: 'Mina Kiosk',
            plainPassword: 'KioskPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
        );

        // Pre-configure existing PIN, remote work toggle on kiosk, and preferredWorkLocation=Remote
        $user->setKioskPinHash(password_hash('4321', \PASSWORD_DEFAULT), new \DateTimeImmutable('2027-03-01 08:00:00', new \DateTimeZone('UTC')));
        $user->setPreferredWorkLocation(WorkLocation::Remote);
        $user->setKioskAllowRemoteToggle(true);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($user);

        // Enable remote work on staff member
        $this->setStaffRemoteWork($facility->getId(), 2027, $staff->id, allowed: true);

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $loginCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();

        // With 0 cards, password <details> starts open
        self::assertNotNull($loginCrawler->filter('[data-kiosk-password-section]')->attr('open'));
        // PIN input uses inputmode="none" by default and forget button sits inside <details data-kiosk-device-options>
        self::assertSame('none', $loginCrawler->filter('#kiosk-pin-input')->attr('inputmode'));
        self::assertCount(1, $loginCrawler->filter('[data-kiosk-toggle-keyboard]'));
        self::assertCount(1, $loginCrawler->filter('[data-kiosk-device-options] [data-kiosk-open-forget]'));

        $pwForm = $loginCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $user->getEmail(),
            'password' => 'KioskPassword123!',
        ]);
        $this->client->submit($pwForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));

        $setupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $setupCrawler->filter('[data-kiosk-pin-setup-form]'));
        self::assertCount(1, $setupCrawler->filter('[data-kiosk-use-existing-pin]'));
        self::assertNotNull($setupCrawler->filter('[data-kiosk-new-pin-fields]')->attr('hidden'));
        self::assertNotNull($setupCrawler->filter('#kiosk-setup-pin')->attr('disabled'));
        self::assertNotNull($setupCrawler->filter('#kiosk-setup-pin-confirm')->attr('disabled'));

        // Submit with existing PIN -> MUST redirect to /kiosk/{facilityId}/punch (NOT /time-tracking)
        $setupToken = (string) $setupCrawler->filter('[data-kiosk-pin-setup-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/kiosk/%s/pin-setup', $facility->getIdString()), [
            '_token' => $setupToken,
            'decision' => 'enable',
            'use_existing_pin' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));
        self::assertNotNull($this->client->getCookieJar()->get(KioskDeviceCookieManager::COOKIE_NAME, '/kiosk'));

        $punchAfterSetup = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        // C1: Kiosk Hard-Firewall applies immediately after pinSetup() - zero external links, 403 on main app routes
        self::assertCount(0, $punchAfterSetup->filter('main a[href]'));
        // Full-width check-in bar sits above the 4-button grid and safely defaults to on_site on shared Kiosk devices
        self::assertCount(1, $punchAfterSetup->filter('[data-checkin-location-form]'));
        self::assertNotNull($punchAfterSetup->filter('[data-checkin-location-form] input[name="work_location"][value="on_site"]')->attr('checked'));
        self::assertNull($punchAfterSetup->filter('[data-checkin-location-form] input[name="work_location"][value="remote"]')->attr('checked'));

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/account/security');
        self::assertResponseStatusCodeSame(403);

        // Log out back to kiosk login -> card exists -> password <details> is now collapsed!
        $logoutForm = $punchAfterSetup->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form();
        $this->client->submit($logoutForm);
        self::assertResponseRedirects($kioskUrl);

        $cardLoginCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $cardLoginCrawler->filter('[data-kiosk-card-grid] > article'));
        self::assertNull($cardLoginCrawler->filter('[data-kiosk-password-section]')->attr('open'));

        // PIN login -> Kiosk Hard Firewall strictly enforced (0 external <a href> inside <main>)
        $pinForm = $cardLoginCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $user->getIdString(),
            'pin' => '4321',
        ]);
        $this->client->submit($pinForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));
        $pinPunchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $pinPunchCrawler->filter('main a[href]'));
    }

    public function testTeamTimeTrackingOverviewMonthYearSelectsPresentFilterAreaScopingAndDashboardCreditsLink(): void
    {
        $this->setClock('2026-03-16 10:30:00');

        $carrier = $this->createCarrier('Traeger TeamTT 26C');
        $facility = $this->createFacility('Kita TeamTT 26C', FacilityType::Kita, 2026, $carrier->getId());
        $this->enableTimeTracking($facility->getId());
        $areaA = $this->createArea($facility->getId(), 'Krippe');
        $areaB = $this->createArea($facility->getId(), 'Elementar');

        $staffWorkingA = $this->createStaff($facility->getId(), 'Anna Anwesend', $areaA);
        $staffCheckedOutA = $this->createStaff($facility->getId(), 'Bernd Ausgestempelt', $areaA);
        $staffWorkingB = $this->createStaff($facility->getId(), 'Cem AndererBereich', $areaB);

        $this->seedTimeRecord($facility->getId(), $staffWorkingA->id, '2026-03-16', PunchSessionStatus::Working, '08:00', null);
        $this->seedTimeRecord($facility->getId(), $staffCheckedOutA->id, '2026-03-16', PunchSessionStatus::CheckedOut, '07:00', '10:00');
        $this->seedTimeRecord($facility->getId(), $staffWorkingB->id, '2026-03-16', PunchSessionStatus::OnBreak, '08:15', null);

        // 1. Unlinked Admin: sees month/year selects, backward-compatible ?month=2026-03, present filter, NO Eigene Stempeluhr link
        $admin = $this->createUser(
            email: 'admin.teamtt@example.test',
            displayName: 'Admin TeamTT',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $this->loginUserWithMfa($admin);

        $compatCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking/overview?month=2026-03', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('3', $compatCrawler->filter('#tt-filter-month-select option[selected]')->attr('value'));
        self::assertSame('2026', $compatCrawler->filter('#tt-filter-year-select option[selected]')->attr('value'));
        self::assertStringNotContainsString('Eigene Stempeluhr', $compatCrawler->filter('.page-header')->text());
        self::assertStringContainsString('Nur gerade Anwesende (2)', $compatCrawler->filter('[data-tt-present-filter]')->text());
        self::assertGreaterThan(0, $compatCrawler->filter('[data-info-tip]')->count());

        // Filter status=present -> shows Anna & Cem, excludes Bernd
        $presentCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking/overview?year=2026&m=3&status=present', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $tableText = $presentCrawler->filter('table.data-table')->text();
        self::assertStringContainsString('Anna Anwesend', $tableText);
        self::assertStringContainsString('Cem AndererBereich', $tableText);
        self::assertStringNotContainsString('Bernd Ausgestempelt', $tableText);

        // 2. Area-restricted ROLE_PLANER (Area A only) -> present filter MUST NOT expose Area B staff or count!
        $restrictedPlanner = $this->createUser(
            email: 'planer.areaA@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'PlanerPassword123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaA],
        );
        $this->loginUserWithMfa($restrictedPlanner);

        $scopedCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking/overview?year=2026&m=3&status=present', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Nur gerade Anwesende (1)', $scopedCrawler->filter('[data-tt-present-filter]')->text());
        $scopedTableText = $scopedCrawler->filter('table.data-table')->text();
        self::assertStringContainsString('Anna Anwesend', $scopedTableText);
        self::assertStringNotContainsString('Cem AndererBereich', $scopedTableText);
        self::assertStringNotContainsString('Bernd Ausgestempelt', $scopedTableText);

        // 3. Linked Leitung sees Eigene Stempeluhr on overview AND Mehrzeit-Gutschriften on time_tracking/dashboard
        $leitung = $this->createUser(
            email: 'leitung.teamtt@example.test',
            displayName: 'Leitung TeamTT',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $staffWorkingA->id,
        );
        $this->loginUserWithMfa($leitung);

        $leitungOverview = $this->client->request('GET', sprintf('/facilities/%s/time-tracking/overview', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Eigene Stempeluhr', $leitungOverview->filter('.page-header')->text());

        $leitungDashboard = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mehrzeit-Gutschriften', $leitungDashboard->filter('.page-header')->text());
        self::assertGreaterThan(0, $leitungDashboard->filter('[data-info-tip]')->count());
    }

    public function testCalendarDayDialogPreservesPersonalViewAndReadOnlyRoleCannotPlanTeamSchedule(): void
    {
        $this->setClock('2026-03-16 09:00:00');

        $carrier = $this->createCarrier('Traeger Cal 26C');
        $facility = $this->createFacility('Kita Cal 26C', FacilityType::Kita, 2026, $carrier->getId());
        $areaId = $this->createArea($facility->getId(), 'Gruppe 1');
        $staff = $this->createStaff($facility->getId(), 'Nora Kalender', $areaId);

        $leitung = $this->createUser(
            email: 'leitung.cal26c@example.test',
            displayName: 'Leitung Cal',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
        );

        // 1. Leitung has ScheduleEdit -> sees mode switcher AND day dialog preserves view=personal & staff
        $this->loginUserWithMfa($leitung);
        $calCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/3/%s', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $calCrawler->filter('.schedule-mode-switcher'));

        $dialogWeekLink = (string) $calCrawler->filter('#calendar-day-dialog-2026-03-16 a[href*="/schedule/2026/"]')->attr('href');
        self::assertStringContainsString('view=personal', $dialogWeekLink);
        self::assertStringContainsString('staff='.$staff->id->toString(), $dialogWeekLink);
        self::assertGreaterThan(0, $calCrawler->filter('[data-info-tip]')->count());

        // 2. Non-employee role WITHOUT ScheduleEdit and WITHOUT ScheduleViewSensitive must NOT get canPlanTeamSchedule=true
        $readOnlyGroup = new PermissionGroupEntity(
            id: (string) Uuid::v7(),
            code: 'planer_readonly_26c',
            name: 'Planer Nur Lesen 26C',
            description: 'Nur oeffentlicher Plan & eigene Ansichten',
            targetRole: UserRole::Planer,
            permissions: [
                Permission::ScheduleViewPublic,
                Permission::EmployeeViewOwnRecords,
            ],
        );
        $this->entityManager->persist($readOnlyGroup);
        $this->entityManager->flush();

        $readOnlyPlanner = $this->createUser(
            email: 'readonly.planer@example.test',
            displayName: 'Readonly Planer',
            plainPassword: 'PlanerPassword123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
            permissionGroupId: $readOnlyGroup->getId(),
        );
        $this->loginUserWithMfa($readOnlyPlanner);
        $roCrawler = $this->client->request('GET', sprintf('/facilities/%s/calendar/month/2026/3/%s', $facility->getIdString(), $staff->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $roCrawler->filter('.schedule-mode-switcher'));
        $roDialogWeekLink = (string) $roCrawler->filter('#calendar-day-dialog-2026-03-16 a[href*="/schedule/2026/"]')->attr('href');
        self::assertStringNotContainsString('view=personal', $roDialogWeekLink);
    }

    public function testApprovalQueueDeduplicationQuotasShiftChangesMyEventsBulkFilterAndTooltips(): void
    {
        $this->setClock('2026-04-06 09:00:00'); // April so March 2026 is a completed month for EES

        $carrier = $this->createCarrier('Traeger Hub 26C');
        $carrier->updateEesVisibilityPolicy(visibleToCarrier: true, visibleToRegionalLead: true, visibleToFacilityLead: true);
        $this->entityManager->flush();
        $facility = $this->createFacility('Kita Hub 26C', FacilityType::Kita, 2026, $carrier->getId());
        $this->enableTimeTracking($facility->getId());
        $areaId = $this->createArea($facility->getId(), 'Sterne');

        $staffLead = $this->createStaff($facility->getId(), 'Lina Leitung', $areaId);
        $staffEmp = $this->createStaff($facility->getId(), 'Emil Erzieher', $areaId);

        $leitung = $this->createUser(
            email: 'leitung.hub26c@example.test',
            displayName: 'Lina Leitung',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $staffLead->id,
        );
        $employee = $this->createUser(
            email: 'emil.hub26c@example.test',
            displayName: 'Emil Erzieher',
            plainPassword: 'EmployeePassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffEmp->id,
        );

        // 1. Employee submits a time correction so management has a pending item
        $this->loginUserWithMfa($employee);
        $empChangesCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $tcForm = $empChangesCrawler->filter('#time-correction-form form')->form([
            'work_date' => '2026-04-02',
            'proposed_start_time' => '08:00',
            'proposed_end_time' => '16:30',
            'proposed_break_minutes' => '30',
            'reason' => 'Terminal nicht reagiert',
        ]);
        $this->client->submit($tcForm);
        self::assertResponseRedirects();

        // Check employee shift-swap labels and progressive disclosure
        self::assertStringContainsString('Eigene neue Zeit von (HH:MM)', $empChangesCrawler->filter('[data-shift-swap-form]')->text());
        self::assertCount(1, $empChangesCrawler->filter('[data-swap-cross-day-toggle]'));
        self::assertNotNull($empChangesCrawler->filter('[data-swap-partner-date-wrap]')->attr('hidden'));
        self::assertNotNull($empChangesCrawler->filter('[data-cov-partner-wrap]')->attr('hidden'));

        // Check tab=requests quick jump pills + (i) tooltips
        $reqCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=requests', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $reqCrawler->filter('.ar-quick-jumps a[href="#ar-own-requests-title"]'));
        self::assertCount(1, $reqCrawler->filter('.ar-quick-jumps a[href="#remote-work-request-form"]'));
        self::assertCount(1, $reqCrawler->filter('.ar-quick-jumps a[href*="/schedule/changes#time-correction-form"]'));
        self::assertGreaterThan(0, $reqCrawler->filter('[data-info-tip]')->count());

        // 2. Leitung checks changes.html.twig: pending banner links to tab=approvals (NO inline /decide form)
        $this->loginUserWithMfa($leitung);
        $mgmtChanges = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $mgmtChanges->filter('#management-time-corrections [data-tc-approvals-link]'));
        self::assertCount(0, $mgmtChanges->filter('#management-time-corrections form[action$="/decide"]'));
        self::assertStringContainsString('Neue Zeit Person 1 von (HH:MM)', $mgmtChanges->filter('[data-shift-swap-form]')->text());

        // Submit cross-day shift swap using partner_work_date
        $swapToken = (string) $mgmtChanges->filter('[data-shift-swap-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/submit', $facility->getIdString()), [
            '_token' => $swapToken,
            'type' => 'shift_swap',
            'work_date' => '2026-04-06',
            'partner_work_date' => '2026-04-08',
            'initiator_staff_id' => $staffLead->id->toString(),
            'partner_staff_id' => $staffEmp->id->toString(),
            'initiator_block1_start' => '08:00',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '09:00',
            'partner_block1_end' => '17:00',
        ]);
        self::assertResponseRedirects();
        $afterSwap = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('06.04.2026 / 08.04.2026', $afterSwap->text());

        // 3. Quotas tab: radio scope toggle, save rule, verify edit button + delete <dialog>
        $quotasCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=quotas', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(2, $quotasCrawler->filter('[data-quota-scope-radio]'));
        self::assertNotNull($quotasCrawler->filter('[data-quota-period-fields]')->attr('hidden'));

        $quotaForm = $quotasCrawler->filter('[data-quota-form]')->form([
            'name' => 'Sommerferien 2026',
            'start_date' => '2026-07-01',
            'end_date' => '2026-08-15',
            'max_per_area' => '1',
            'max_per_facility' => '2',
        ]);
        $this->client->submit($quotaForm);
        self::assertResponseRedirects();

        $quotasAfter = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $quotasAfter->filter('[data-quota-edit-trigger]'));
        self::assertCount(1, $quotasAfter->filter('dialog#delete-quota-dialog'));
        self::assertCount(1, $quotasAfter->filter('button[data-row-dialog-target="delete-quota-dialog"]'));
        self::assertStringContainsString('Sommerferien 2026', $quotasAfter->text());

        // 4. Sick leave tab: record KO sick leave -> tab=sick_leave shows link to tab=approvals, NOT duplicate button!
        $sickCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=sick_leave', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $sickForm = $sickCrawler->filter('form[action$="/requests/sick-leave"]')->form([
            'staff_id' => $staffEmp->id->toString(),
            'sick_leave_type' => 'Karenztag',
            'start_date' => '2026-04-06',
            'end_date' => '2026-04-06',
        ]);
        $this->client->submit($sickForm);
        self::assertResponseRedirects();

        $sickAfter = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $sickAfter->filter('[data-require-cert-trigger]'));
        self::assertStringContainsString('Attest in Genehmigungen', $sickAfter->text());

        // Approvals tab has the canonical KO->KA action button AND pending time correction
        $approvalsCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $approvalsCrawler->filter('[data-require-cert-trigger]'));
        /** @var TimeCorrectionRequestRepositoryInterface $tcRepo */
        $tcRepo = static::getContainer()->get(TimeCorrectionRequestRepositoryInterface::class);
        self::assertCount(1, $tcRepo->findByFacilityAndStaff($facility->getId(), $staffEmp->id));

        // 5. My Events: empty state links to Regel-Studio #event-templates + Zum Wochenplan + Ganztags + Weekend
        $this->clearDayEventTemplates($facility->getId(), 2026);
        $myEventsEmpty = $this->client->request('GET', sprintf('/facilities/%s/schedule/my-events?year=2026&week=15', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Zum Wochenplan', $myEventsEmpty->filter('.page-header')->text());
        self::assertCount(1, $myEventsEmpty->filter('a[href*="/automation#event-templates"]'));

        // Enable a self-entry template, then test Ganztags checkbox & ?weekend=1 Saturday submission
        $this->addSelfEntryEventTemplate($facility->getId(), 2026);
        $myEventsWeekend = $this->client->request('GET', sprintf('/facilities/%s/schedule/my-events?year=2026&week=15&weekend=1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $myEventsWeekend->filter('[data-my-event-all-day]'));
        self::assertStringContainsString('Sa 11.04.', $myEventsWeekend->filter('#my-event-date')->text());

        $addEventForm = $myEventsWeekend->filter('[data-my-events-form]')->form([
            'date' => '2026-04-11',
            'template_id' => 'tpl-self-26c',
            'start_time' => '',
            'end_time' => '',
            'note' => 'Tag der offenen Tuer',
        ]);
        $this->client->submit($addEventForm);
        self::assertResponseRedirects();
        $afterWeekendEvent = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Tag der offenen Tuer', $afterWeekendEvent->text());

        // 6. Single & Bulk Timesheets: unified buttons, bulk EES filter pills, jump index, tooltips
        $singleTs = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facility->getIdString(), $staffLead->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Drucken', $singleTs->filter('[data-print-trigger]')->text());
        self::assertStringContainsString('Als PDF speichern', $singleTs->filter('.page-header')->text());
        self::assertCount(1, $singleTs->filter('[data-timesheet-unsaved-message]'));
        self::assertCount(1, $singleTs->filter('[data-signature-typed-name-hint]'));
        self::assertGreaterThan(0, $singleTs->filter('[data-info-tip]')->count());

        $bulkTs = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/bulk/2026/3', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Drucken', $bulkTs->filter('[data-print-trigger]')->text());
        self::assertStringContainsString('Als PDF speichern', $bulkTs->filter('.page-header')->text());
        self::assertCount(4, $bulkTs->filter('[data-bulk-ees-filter]'));
        self::assertCount(2, $bulkTs->filter('[data-bulk-jump-link]'));
        self::assertCount(2, $bulkTs->filter('[data-bulk-sheet]'));
        self::assertGreaterThan(0, $bulkTs->filter('[data-info-tip]')->count());
    }

    private function setClock(string $dateTime): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable($dateTime, new \DateTimeZone('Europe/Berlin')));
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

    private function createStaff(FacilityId $facilityId, string $name, AreaId $areaId): StaffMemberRecord
    {
        /** @var CreateStaffMemberHandler $handler */
        $handler = static::getContainer()->get(CreateStaffMemberHandler::class);

        return $handler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityId,
            displayName: $name,
            areaId: $areaId,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            azvDays: 2.0,
            regenerationDays: 2.0,
            isActive: true,
        ));
    }

    private function setStaffRemoteWork(
        FacilityId $facilityId,
        int $year,
        StaffId $staffId,
        bool $allowed,
    ): void {
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facilityId, $year);
        self::assertNotNull($snapshot);

        $updatedStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                $updatedStaff[] = new StaffMemberRecord(
                    id: $member->id,
                    displayName: $member->displayName,
                    personnelNumber: $member->personnelNumber,
                    areaId: $member->areaId,
                    isMinor: $member->isMinor,
                    weeklyWorkDays: $member->weeklyWorkDays,
                    weeklyHours: $member->weeklyHours,
                    annualLeaveDays: $member->annualLeaveDays,
                    carryoverLeaveDays: $member->carryoverLeaveDays,
                    overtimeCarryoverMinutes: $member->overtimeCarryoverMinutes,
                    azvDays: $member->azvDays,
                    regenerationDays: $member->regenerationDays,
                    sortOrder: $member->sortOrder,
                    isActive: $member->isActive,
                    remoteWorkAllowed: $allowed,
                );
            } else {
                $updatedStaff[] = $member;
            }
        }

        $workspaceRepo->save($snapshot->withStaffMembers($updatedStaff));
    }

    private function clearDayEventTemplates(FacilityId $facilityId, int $year): void
    {
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facilityId, $year);
        self::assertNotNull($snapshot);

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
        $updatedConfig = $config->withDayEventTemplates([
            new DayEventTemplateRecord(
                id: 'tpl-lead-only-26c',
                code: 'L',
                name: 'Leitungsrunde',
                countsInGroupCoverage: false,
                allowEmployeeSelfEntry: false,
                requiresTargetArea: false,
                supportsPrivateNote: false,
                isActive: true,
            ),
        ]);

        $workspaceRepo->save($snapshot->withAutomationConfig($updatedConfig));
    }

    private function addSelfEntryEventTemplate(FacilityId $facilityId, int $year): void
    {
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facilityId, $year);
        self::assertNotNull($snapshot);

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
        $updatedConfig = $config->withDayEventTemplates([
            ...$config->dayEventTemplates,
            new DayEventTemplateRecord(
                id: 'tpl-self-26c',
                code: 'E',
                name: 'Elterngespraech',
                countsInGroupCoverage: false,
                allowEmployeeSelfEntry: true,
                requiresTargetArea: false,
                supportsPrivateNote: true,
                isActive: true,
            ),
        ]);

        $weeks = $snapshot->weeks;
        $weeks[] = new WeekScheduleRecord(
            weekNumber: 15,
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $snapshot->staffMembers[0]->id,
                    days: [
                        1 => new DayEntryRecord(dayOfWeek: 1, block1: new ShiftBlockRecord(8, 0, 16, 0)),
                    ],
                ),
            ],
        );

        $workspaceRepo->save($snapshot->withWeeks($weeks)->withAutomationConfig($updatedConfig));
    }

    private function seedTimeRecord(
        FacilityId $facilityId,
        StaffId $staffId,
        string $workDateIso,
        PunchSessionStatus $status,
        string $startTime,
        ?string $endTime,
    ): void {
        $tz = new \DateTimeZone('Europe/Berlin');
        $startAt = new \DateTimeImmutable($workDateIso.' '.$startTime.':00', $tz);
        $endAt = $endTime !== null ? new \DateTimeImmutable($workDateIso.' '.$endTime.':00', $tz) : null;
        $workDate = new \DateTimeImmutable($workDateIso.' 00:00:00', $tz);

        $record = new TimeRecordEntity(
            id: (string) Uuid::v7(),
            facilityId: $facilityId,
            staffId: $staffId,
            workDate: $workDate,
            now: $startAt,
        );

        $segments = [new TimeInterval($startAt, $endAt)];
        $breaks = $status === PunchSessionStatus::OnBreak
            ? [new TimeInterval($startAt->modify('+90 minutes'), null)]
            : [];

        $state = new PunchState($status, $segments, $breaks);
        $result = new TrackedWorkTimeResult(
            grossMinutes: new Minutes($endAt !== null ? 180 : 0),
            stampedBreakMinutes: new Minutes(0),
            statutoryBreakMinutes: new Minutes(0),
            effectiveBreakMinutes: new Minutes(0),
            statutoryBreakTopUpMinutes: new Minutes(0),
            netMinutes: new Minutes($endAt !== null ? 180 : 0),
            rawStampedBreakMinutes: new Minutes(0),
            appliedBreakGraceMinutes: new Minutes(0),
        );

        $record->applyPunchTransition($state, $result, $endAt ?? $startAt);

        /** @var TimeRecordRepositoryInterface $repo */
        $repo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $repo->save($record);
    }
}
