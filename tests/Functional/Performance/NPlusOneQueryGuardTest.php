<?php

declare(strict_types=1);

namespace App\Tests\Functional\Performance;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Support\Domain\SupportTicketCategory;
use App\Support\Domain\SupportTicketMessageAuthorSide;
use App\Support\Domain\SupportTicketUrgency;
use App\Support\Infrastructure\Persistence\Entity\SupportTagEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketMessageEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketTagEntity;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\Doctrine\SqlQueryCounter;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\Uid\Uuid;

final class NPlusOneQueryGuardTest extends DatabaseWebTestCase
{
    private const string PASSWORD = 'QueryBudgetGuardPassword2026!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        if (static::getContainer()->has(SqlQueryCounter::class)) {
            /** @var SqlQueryCounter $counter */
            $counter = static::getContainer()->get(SqlQueryCounter::class);
            $counter->stop();
        }

        parent::tearDown();
    }

    public function testWeeklyScheduleScalesInConstantQueriesWithStaffAndSecondments(): void
    {
        $this->freezeClock('2026-06-10 09:00:00');
        $carrier = $this->createCarrier('Traeger Schedule Budget');
        $facility = $this->createFacility('Kita Ziel Schedule', planningYear: 2026, carrierId: $carrier->getId());
        $sourceFacility = $this->createFacility('Kita Quelle Schedule', planningYear: 2026, carrierId: $carrier->getId());
        $admin = $this->createUser('admin-sched@example.test', 'Admin Schedule', self::PASSWORD, UserRole::SuperAdmin);
        $this->loginUserWithMfa($admin);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var StaffSecondmentRepositoryInterface $secondmentRepo */
        $secondmentRepo = static::getContainer()->get(StaffSecondmentRepositoryInterface::class);

        $this->seedStaffAndSecondments($workspaceRepo, $secondmentRepo, $facility->getId(), $sourceFacility->getId(), $carrier->getIdString(), $admin->getIdString(), 2);
        [$qSmall, $sqlSmall] = $this->measureGetQueries(sprintf('/facilities/%s/schedule/2026/24', $facility->getIdString()));

        $this->seedStaffAndSecondments($workspaceRepo, $secondmentRepo, $facility->getId(), $sourceFacility->getId(), $carrier->getIdString(), $admin->getIdString(), 8);
        [$qLarge, $sqlLarge] = $this->measureGetQueries(sprintf('/facilities/%s/schedule/2026/24', $facility->getIdString()));

        $this->assertConstantQueryBudget('Weekly schedule (staff + secondments)', $qSmall, $qLarge, 42, $sqlSmall, $sqlLarge);
    }

    public function testBulkMonthlyTimesheetWithSignaturesScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Bulk Timesheet');
        $facility = $this->createFacility('Kita Bulk Timesheet', planningYear: 2026, carrierId: $carrier->getId());
        $admin = $this->createUser('admin-bulk@example.test', 'Admin Bulk', self::PASSWORD, UserRole::SuperAdmin);
        $this->loginUserWithMfa($admin);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var TimesheetSignatureRepositoryInterface $signatureRepo */
        $signatureRepo = static::getContainer()->get(TimesheetSignatureRepositoryInterface::class);

        $smallStaff = $this->seedFacilityStaff($workspaceRepo, $facility->getId(), 'Kita Bulk Timesheet', 2);
        $this->seedSignaturesForStaff($signatureRepo, $facility->getId(), $admin->getId(), $smallStaff, 2026, 6);
        [$qSmall, $sqlSmall] = $this->measureGetQueries(sprintf('/facilities/%s/reports/timesheet/bulk/2026/6', $facility->getIdString()));

        $largeStaff = $this->seedFacilityStaff($workspaceRepo, $facility->getId(), 'Kita Bulk Timesheet', 8, $smallStaff);
        $this->seedSignaturesForStaff($signatureRepo, $facility->getId(), $admin->getId(), array_slice($largeStaff, 2), 2026, 6);
        [$qLarge, $sqlLarge] = $this->measureGetQueries(sprintf('/facilities/%s/reports/timesheet/bulk/2026/6', $facility->getIdString()));

        $this->assertConstantQueryBudget('Bulk monthly timesheet (with EES signatures)', $qSmall, $qLarge, 36, $sqlSmall, $sqlLarge);
    }

    public function testFunctionOverviewWithPhotosScalesInConstantQueriesForFacilityAndCarrier(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Functions Budget');
        $facility = $this->createFacility('Kita Functions Budget', planningYear: 2026, carrierId: $carrier->getId());
        $admin = $this->createUser('admin-func@example.test', 'Admin Functions', self::PASSWORD, UserRole::SuperAdmin);
        $this->loginUserWithMfa($admin);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);

        $smallStaff = $this->seedFacilityStaffWithRolesAndAvatars($workspaceRepo, $facility->getId(), 'Kita Functions Budget', 2);
        [$qFacSmall, $sqlFacSmall] = $this->measureGetQueries(sprintf('/facilities/%s/functions?show_photos=1', $facility->getIdString()));
        [$qCarSmall, $sqlCarSmall] = $this->measureGetQueries(sprintf('/carriers/%s/functions?show_photos=1', $carrier->getIdString()));

        $this->seedFacilityStaffWithRolesAndAvatars($workspaceRepo, $facility->getId(), 'Kita Functions Budget', 8, $smallStaff);
        [$qFacLarge, $sqlFacLarge] = $this->measureGetQueries(sprintf('/facilities/%s/functions?show_photos=1', $facility->getIdString()));
        [$qCarLarge, $sqlCarLarge] = $this->measureGetQueries(sprintf('/carriers/%s/functions?show_photos=1', $carrier->getIdString()));

        $this->assertConstantQueryBudget('Facility function overview (show_photos=1)', $qFacSmall, $qFacLarge, 26, $sqlFacSmall, $sqlFacLarge);
        $this->assertConstantQueryBudget('Carrier function overview (show_photos=1)', $qCarSmall, $qCarLarge, 25, $sqlCarSmall, $sqlCarLarge);
    }

    public function testAdminSupportInboxWithTagsAndMessagesScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $admin = $this->createUser('admin-support@example.test', 'Admin Support', self::PASSWORD, UserRole::SuperAdmin);
        $reporter = $this->createUser('reporter-support@example.test', 'Reporter Support', self::PASSWORD, UserRole::Admin);
        $this->loginUserWithMfa($admin);

        $tags = $this->seedSupportTags(['Dringend', 'Abrechnung']);
        $this->seedSupportTickets($reporter->getId(), $admin->getId(), $tags, 1, 2);
        [$qSmall, $sqlSmall] = $this->measureGetQueries('/admin/support');

        $this->seedSupportTickets($reporter->getId(), $admin->getId(), $tags, 3, 8);
        [$qLarge, $sqlLarge] = $this->measureGetQueries('/admin/support');

        $this->assertConstantQueryBudget('Admin support inbox (tickets + tags + messages)', $qSmall, $qLarge, 20, $sqlSmall, $sqlLarge);
    }

    public function testAdminNotificationsWithAssignedSupportTicketsScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $admin = $this->createUser('admin-notif@example.test', 'Admin Notif', self::PASSWORD, UserRole::SuperAdmin);
        $reporter = $this->createUser('reporter-notif@example.test', 'Reporter Notif', self::PASSWORD, UserRole::Admin);
        $this->loginUserWithMfa($admin);

        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $tags = $this->seedSupportTags(['Support', 'Technik']);

        $this->seedNotifications($dispatcher, $admin->getId(), 1, 2);
        $this->seedSupportTickets($reporter->getId(), $admin->getId(), $tags, 1, 2);
        [$qSmall, $sqlSmall] = $this->measureGetQueries('/notifications');

        $this->seedNotifications($dispatcher, $admin->getId(), 3, 8);
        $this->seedSupportTickets($reporter->getId(), $admin->getId(), $tags, 3, 8);
        [$qLarge, $sqlLarge] = $this->measureGetQueries('/notifications');

        $this->assertConstantQueryBudget('Admin notifications + assigned support tickets', $qSmall, $qLarge, 18, $sqlSmall, $sqlLarge);
    }

    public function testStaffListWithIncomingSecondmentsScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-10 09:00:00');
        $carrier = $this->createCarrier('Traeger Staff Budget');
        $facility = $this->createFacility('Kita Ziel Staff', planningYear: 2026, carrierId: $carrier->getId());
        $sourceFacility = $this->createFacility('Kita Quelle Staff', planningYear: 2026, carrierId: $carrier->getId());
        $admin = $this->createUser('admin-staff@example.test', 'Admin Staff', self::PASSWORD, UserRole::SuperAdmin);
        $this->loginUserWithMfa($admin);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var StaffSecondmentRepositoryInterface $secondmentRepo */
        $secondmentRepo = static::getContainer()->get(StaffSecondmentRepositoryInterface::class);

        $this->seedStaffAndSecondments($workspaceRepo, $secondmentRepo, $facility->getId(), $sourceFacility->getId(), $carrier->getIdString(), $admin->getIdString(), 2);
        [$qSmall, $sqlSmall] = $this->measureGetQueries(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->seedStaffAndSecondments($workspaceRepo, $secondmentRepo, $facility->getId(), $sourceFacility->getId(), $carrier->getIdString(), $admin->getIdString(), 8);
        [$qLarge, $sqlLarge] = $this->measureGetQueries(sprintf('/facilities/%s/staff', $facility->getIdString()));

        $this->assertConstantQueryBudget('Staff list (own staff + incoming secondments)', $qSmall, $qLarge, 33, $sqlSmall, $sqlLarge);
    }

    public function testFacilityListScalesInConstantQueriesForCarrierAndAdmin(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Facility List Budget');
        $carrierUser = $this->createUser(
            email: 'carrier-list@example.test',
            displayName: 'Traeger Leitung',
            plainPassword: self::PASSWORD,
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $this->loginUserWithMfa($carrierUser);

        /** @var LeadApproverManagerInterface $approverManager */
        $approverManager = static::getContainer()->get(LeadApproverManagerInterface::class);

        $this->seedCarrierFacilitiesWithLeadApproval($carrier->getId(), $carrierUser->getId(), $approverManager, 1, 2);
        [$qSmall, $sqlSmall] = $this->measureGetQueries('/facilities');

        $this->seedCarrierFacilitiesWithLeadApproval($carrier->getId(), $carrierUser->getId(), $approverManager, 3, 8);
        [$qLarge, $sqlLarge] = $this->measureGetQueries('/facilities');

        $this->assertConstantQueryBudget('Facility list (carrier + lead approval policy)', $qSmall, $qLarge, 20, $sqlSmall, $sqlLarge);
    }

    public function testRegelStudioScalesInConstantQueriesWithStaffAndRuleTemplates(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Studio Budget');
        $facility = $this->createFacility('Kita Regel-Studio Budget', planningYear: 2026, carrierId: $carrier->getId());
        $admin = $this->createUser('admin-studio-budget@example.test', 'Admin Studio Budget', self::PASSWORD, UserRole::SuperAdmin);
        $this->loginUserWithMfa($admin);

        $facility->replaceRuleTemplates([
            new RuleTemplateRecord('tpl-n1-1', 'Kein Fruehdienst', RulePriority::Must, earliestStartTime: '08:00'),
            new RuleTemplateRecord('tpl-n1-2', 'Mittwoch frei', RulePriority::Must, blockedWeekdays: [3]),
            new RuleTemplateRecord('tpl-n1-3', 'Freitag Wunsch', RulePriority::Should, preferredWeekdays: [5], maxShiftTypeId: 'st-1', maxShiftCount: 4, maxShiftPeriod: RollingRulePeriod::days(60)),
        ]);
        $this->entityManager->flush();

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);

        $smallStaff = $this->seedFacilityStaffWithRuleProfiles($workspaceRepo, $facility->getId(), 'Kita Regel-Studio Budget', 2);
        [$qSmall, $sqlSmall] = $this->measureGetQueries(sprintf('/facilities/%s/automation', $facility->getIdString()));

        $this->seedFacilityStaffWithRuleProfiles($workspaceRepo, $facility->getId(), 'Kita Regel-Studio Budget', 8, $smallStaff);
        [$qLarge, $sqlLarge] = $this->measureGetQueries(sprintf('/facilities/%s/automation', $facility->getIdString()));

        $this->assertConstantQueryBudget('Regel-Studio (staff + rule templates + effective profiles)', $qSmall, $qLarge, 25, $sqlSmall, $sqlLarge);
    }

    public function testFacilityDashboardScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Dashboard Budget');
        $facility = $this->createFacility('Kita Dashboard Budget', planningYear: 2026, carrierId: $carrier->getId());
        $guestFacility = $this->createFacility('Kita Dashboard Gast', planningYear: 2026, carrierId: $carrier->getId());
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            timeTrackingEnabledFrom: new \DateTimeImmutable('2026-05-01'),
        );
        $this->entityManager->flush();

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var StaffSecondmentRepositoryInterface $secondmentRepo */
        $secondmentRepo = static::getContainer()->get(StaffSecondmentRepositoryInterface::class);
        /** @var TimesheetSignatureRepositoryInterface $signatureRepo */
        $signatureRepo = static::getContainer()->get(TimesheetSignatureRepositoryInterface::class);

        $smallStaff = $this->seedFacilityStaff($workspaceRepo, $facility->getId(), 'Kita Dashboard Budget', 2);
        $lead = $this->createUser(
            email: 'lead-dash-budget@example.test',
            displayName: 'Lead Dash Budget',
            plainPassword: self::PASSWORD,
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $smallStaff[0]->id,
        );
        $this->seedSignaturesForStaff($signatureRepo, $facility->getId(), $lead->getId(), [$smallStaff[0]], 2026, 5);
        $secondmentRepo->save(new StaffSecondmentRecord(
            id: Uuid::v7()->toRfc4122(),
            carrierId: $carrier->getIdString(),
            staffId: $smallStaff[0]->id->toString(),
            sourceFacilityId: $facility->getIdString(),
            targetFacilityId: $guestFacility->getIdString(),
            startDate: '2026-06-16',
            endDate: '2026-06-16',
            createdByUserId: $lead->getIdString(),
            createdAt: new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC')),
        ));
        $this->seedDashboardPunchesAndRequests($facility->getId(), $lead->getId(), $smallStaff);

        $this->client->loginUser($lead);
        [$qSmall, $sqlSmall] = $this->measureGetQueries(sprintf('/facilities/%s/dashboard', $facility->getIdString()));

        $largeStaff = $this->seedFacilityStaff($workspaceRepo, $facility->getId(), 'Kita Dashboard Budget', 8, $smallStaff);
        $this->seedDashboardPunchesAndRequests($facility->getId(), $lead->getId(), array_slice($largeStaff, 2));
        [$qLarge, $sqlLarge] = $this->measureGetQueries(sprintf('/facilities/%s/dashboard', $facility->getIdString()));

        $this->assertConstantQueryBudget('Facility dashboard (linked lead + live presence + EES + week)', $qSmall, $qLarge, 32, $sqlSmall, $sqlLarge);
    }

    public function testRegionalDashboardScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Regional Cockpit Budget');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var RegionalLeadScopeManagerInterface $scopeManager */
        $scopeManager = static::getContainer()->get(RegionalLeadScopeManagerInterface::class);

        $smallFacilityIds = $this->seedCockpitFacilitiesWithLeadsAndActivity($carrier->getId(), $workspaceRepo, 'Region', 1, 2);
        $regionalLead = $this->createUser(
            email: 'reg-cockpit-budget@example.test',
            displayName: 'Regional Cockpit Budget',
            plainPassword: self::PASSWORD,
            role: UserRole::RegionalLead,
            facilityId: null,
            carrierId: $carrier->getId(),
            regionalFacilityIds: $smallFacilityIds,
        );
        $this->loginUserWithMfa($regionalLead);

        [$qSmall, $sqlSmall] = $this->measureGetQueries('/region/dashboard');

        $moreFacilityIds = $this->seedCockpitFacilitiesWithLeadsAndActivity($carrier->getId(), $workspaceRepo, 'Region', 3, 6);
        $scopeManager->replaceAssignedFacilities($regionalLead->getId(), [...$smallFacilityIds, ...$moreFacilityIds]);
        [$qLarge, $sqlLarge] = $this->measureGetQueries('/region/dashboard');

        $this->assertConstantQueryBudget('Regional dashboard (assigned facilities + leads + batch rollups)', $qSmall, $qLarge, 25, $sqlSmall, $sqlLarge);
    }

    public function testCarrierDashboardScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Carrier Cockpit Budget');
        $carrierUser = $this->createUser(
            email: 'carrier-cockpit-budget@example.test',
            displayName: 'Carrier Cockpit Budget',
            plainPassword: self::PASSWORD,
            role: UserRole::Carrier,
            facilityId: null,
            carrierId: $carrier->getId(),
        );
        $this->loginUserWithMfa($carrierUser);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);

        $smallFacilityIds = $this->seedCockpitFacilitiesWithLeadsAndActivity($carrier->getId(), $workspaceRepo, 'Carrier', 1, 2);
        $this->createUser('reg-budget-1@example.test', 'Regional 01', self::PASSWORD, UserRole::RegionalLead, facilityId: null, carrierId: $carrier->getId(), regionalFacilityIds: $smallFacilityIds);
        [$qSmall, $sqlSmall] = $this->measureGetQueries(sprintf('/carriers/%s/dashboard', $carrier->getIdString()));

        $moreFacilityIds = $this->seedCockpitFacilitiesWithLeadsAndActivity($carrier->getId(), $workspaceRepo, 'Carrier', 3, 6);
        $this->createUser('reg-budget-2@example.test', 'Regional 02', self::PASSWORD, UserRole::RegionalLead, facilityId: null, carrierId: $carrier->getId(), regionalFacilityIds: array_slice($moreFacilityIds, 0, 2));
        $this->createUser('reg-budget-3@example.test', 'Regional 03', self::PASSWORD, UserRole::RegionalLead, facilityId: null, carrierId: $carrier->getId(), regionalFacilityIds: array_slice($moreFacilityIds, 2));
        [$qLarge, $sqlLarge] = $this->measureGetQueries(sprintf('/carriers/%s/dashboard', $carrier->getIdString()));

        $this->assertConstantQueryBudget('Carrier dashboard (facilities + regional leads + batch rollups)', $qSmall, $qLarge, 28, $sqlSmall, $sqlLarge);
    }

    public function testAnnualAbsenceCalendarScalesInConstantQueries(): void
    {
        $this->freezeClock('2026-06-15 09:00:00');
        $carrier = $this->createCarrier('Traeger Annual Calendar Budget');
        $facility = $this->createFacility('Kita Jahreskalender Budget', planningYear: 2026, carrierId: $carrier->getId());
        $lead = $this->createUser(
            email: 'lead-cal-budget@example.test',
            displayName: 'Lead Cal Budget',
            plainPassword: self::PASSWORD,
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($lead);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $now = new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('UTC'));

        $smallStaff = $this->seedFacilityStaff($workspaceRepo, $facility->getId(), 'Kita Jahreskalender Budget', 2);
        foreach ($smallStaff as $idx => $member) {
            $req = new AbsenceRequestEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facility->getId(),
                staffId: $member->id,
                requestedByUserId: $lead->getId(),
                type: AbsenceRequestType::Urlaub,
                startDate: new \DateTimeImmutable(sprintf('2026-07-%02d', 6 + $idx)),
                endDate: new \DateTimeImmutable(sprintf('2026-07-%02d', 7 + $idx)),
                createdAt: $now,
            );
            $req->approve($lead->getId(), 'Lead Cal Budget', $now);
            $this->entityManager->persist($req);
        }
        $this->entityManager->flush();

        [$qSmall, $sqlSmall] = $this->measureGetQueries(sprintf('/facilities/%s/requests?tab=calendar&year=2026', $facility->getIdString()));

        $largeStaff = $this->seedFacilityStaff($workspaceRepo, $facility->getId(), 'Kita Jahreskalender Budget', 8, $smallStaff);
        foreach (array_slice($largeStaff, 2) as $idx => $member) {
            $req = new AbsenceRequestEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facility->getId(),
                staffId: $member->id,
                requestedByUserId: $lead->getId(),
                type: AbsenceRequestType::Urlaub,
                startDate: new \DateTimeImmutable(sprintf('2026-08-%02d', 3 + $idx)),
                endDate: new \DateTimeImmutable(sprintf('2026-08-%02d', 4 + $idx)),
                createdAt: $now,
            );
            if ($idx % 2 === 0) {
                $req->approve($lead->getId(), 'Lead Cal Budget', $now);
            }
            $this->entityManager->persist($req);
            $this->entityManager->persist(new SickLeaveRecordEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facility->getId(),
                staffId: $member->id,
                sickLeaveType: SickLeaveType::KrankMitAttest,
                startDate: new \DateTimeImmutable(sprintf('2026-09-%02d', 7 + $idx)),
                endDate: new \DateTimeImmutable(sprintf('2026-09-%02d', 7 + $idx)),
                recordedByUserId: $lead->getId(),
                createdAt: $now,
            ));
        }
        $this->entityManager->flush();

        [$qLarge, $sqlLarge] = $this->measureGetQueries(sprintf('/facilities/%s/requests?tab=calendar&year=2026', $facility->getIdString()));

        $this->assertConstantQueryBudget('Annual absence calendar (?tab=calendar, 12 months)', $qSmall, $qLarge, 26, $sqlSmall, $sqlLarge);
    }

    /**
     * @return array{0: int, 1: list<string>}
     */
    private function measureGetQueries(string $uri): array
    {
        $this->entityManager->clear();
        /** @var SqlQueryCounter $counter */
        $counter = static::getContainer()->get(SqlQueryCounter::class);
        $counter->start();

        try {
            $this->client->request('GET', $uri);
            self::assertResponseIsSuccessful(sprintf('Expected HTTP 200 for GET %s.', $uri));
        } finally {
            $counter->stop();
        }

        return [$counter->getCount(), $counter->getQueries()];
    }

    /**
     * @param list<string> $sqlSmall
     * @param list<string> $sqlLarge
     */
    private function assertConstantQueryBudget(
        string $label,
        int $qSmall,
        int $qLarge,
        int $maxBudget,
        array $sqlSmall,
        array $sqlLarge,
    ): void {
        self::assertGreaterThan(0, $qSmall, sprintf('[%s] Expected DBAL query counter to record > 0 queries.', $label));
        self::assertSame(
            $qSmall,
            $qLarge,
            sprintf(
                "[%s] N+1 query scaling detected: small dataset executed %d queries, large dataset executed %d queries (delta +%d).\n--- Large SQL ---\n%s\n--- Small SQL ---\n%s",
                $label,
                $qSmall,
                $qLarge,
                $qLarge - $qSmall,
                implode("\n", $sqlLarge),
                implode("\n", $sqlSmall),
            ),
        );
        self::assertLessThanOrEqual(
            $maxBudget,
            $qLarge,
            sprintf(
                "[%s] Query count %d exceeded budget %d.\n--- SQL ---\n%s",
                $label,
                $qLarge,
                $maxBudget,
                implode("\n", $sqlLarge),
            ),
        );
    }

    private function freezeClock(string $utcDateTime): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable($utcDateTime, new \DateTimeZone('UTC')));
    }

    /**
     * @param list<StaffMemberRecord> $existing
     *
     * @return list<StaffMemberRecord>
     */
    private function seedFacilityStaff(
        PlanningWorkspaceRepositoryInterface $workspaceRepo,
        FacilityId $facilityId,
        string $facilityName,
        int $totalCount,
        array $existing = [],
    ): array {
        $members = $existing;
        for ($i = count($existing) + 1; $i <= $totalCount; ++$i) {
            $members[] = new StaffMemberRecord(
                id: StaffId::fromString(Uuid::v7()->toRfc4122()),
                displayName: sprintf('Mitarbeiterin %02d', $i),
                personnelNumber: sprintf('PN-%03d', $i),
                areaId: null,
                isMinor: false,
                weeklyWorkDays: 5,
                weeklyHours: 39.0,
                annualLeaveDays: 30.0,
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: 0.0,
                regenerationDays: 0.0,
                sortOrder: $i,
                isActive: true,
            );
        }

        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facilityName,
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: $members,
        ));

        return $members;
    }

    /**
     * @param list<StaffMemberRecord> $existing
     *
     * @return list<StaffMemberRecord>
     */
    private function seedFacilityStaffWithRolesAndAvatars(
        PlanningWorkspaceRepositoryInterface $workspaceRepo,
        FacilityId $facilityId,
        string $facilityName,
        int $totalCount,
        array $existing = [],
    ): array {
        $members = $existing;
        for ($i = count($existing) + 1; $i <= $totalCount; ++$i) {
            $staffId = StaffId::fromString(Uuid::v7()->toRfc4122());
            $members[] = new StaffMemberRecord(
                id: $staffId,
                displayName: sprintf('Funktion Kraft %02d', $i),
                personnelNumber: sprintf('FK-%03d', $i),
                areaId: null,
                isMinor: false,
                weeklyWorkDays: 5,
                weeklyHours: 39.0,
                annualLeaveDays: 30.0,
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: 0.0,
                regenerationDays: 0.0,
                sortOrder: $i,
                isActive: true,
                kitaRoles: [
                    new KitaRoleAssignmentRecord(
                        role: KitaAdditionalRole::Ersthelfer,
                        validUntil: '2027-12-31',
                    ),
                ],
            );

            $user = $this->createUser(
                email: sprintf('func-staff-%02d@example.test', $i),
                displayName: sprintf('Funktion Kraft %02d', $i),
                plainPassword: self::PASSWORD,
                role: UserRole::Mitarbeiter,
                facilityId: $facilityId,
                linkedStaffId: $staffId,
            );
            $user->setAvatarFilename(sprintf('avatar-%02d.webp', $i));
        }

        $this->entityManager->flush();

        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: $facilityName,
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: $members,
        ));

        return $members;
    }

    private function seedStaffAndSecondments(
        PlanningWorkspaceRepositoryInterface $workspaceRepo,
        StaffSecondmentRepositoryInterface $secondmentRepo,
        FacilityId $targetFacilityId,
        FacilityId $sourceFacilityId,
        string $carrierIdString,
        string $adminUserIdString,
        int $totalCount,
    ): void {
        $loadedTarget = $workspaceRepo->load($targetFacilityId, 2026);
        $loadedSource = $workspaceRepo->load($sourceFacilityId, 2026);
        $existingTarget = $loadedTarget->staffMembers ?? [];
        $existingSource = $loadedSource->staffMembers ?? [];

        $this->seedFacilityStaff($workspaceRepo, $targetFacilityId, 'Kita Ziel', $totalCount, $existingTarget);
        $sourceMembers = $this->seedFacilityStaff($workspaceRepo, $sourceFacilityId, 'Kita Quelle', $totalCount, $existingSource);

        $now = new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'));
        for ($i = count($existingSource); $i < count($sourceMembers); ++$i) {
            $secondmentRepo->save(new StaffSecondmentRecord(
                id: Uuid::v7()->toRfc4122(),
                carrierId: $carrierIdString,
                staffId: $sourceMembers[$i]->id->toString(),
                sourceFacilityId: $sourceFacilityId->toString(),
                targetFacilityId: $targetFacilityId->toString(),
                startDate: '2026-06-08',
                endDate: '2026-06-21',
                createdByUserId: $adminUserIdString,
                createdAt: $now,
            ));
        }
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function seedSignaturesForStaff(
        TimesheetSignatureRepositoryInterface $signatureRepo,
        FacilityId $facilityId,
        UserId $signerUserId,
        array $staffMembers,
        int $year,
        int $month,
    ): void {
        $signedAt = new \DateTimeImmutable('2026-06-30 16:00:00', new \DateTimeZone('UTC'));
        foreach ($staffMembers as $member) {
            $payload = json_encode(['staff' => $member->id->toString(), 'year' => $year, 'month' => $month], JSON_THROW_ON_ERROR);
            $signatureRepo->save(new TimesheetSignatureEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facilityId,
                staffId: $member->id,
                year: $year,
                month: $month,
                signerUserId: $signerUserId,
                signerNameSnapshot: $member->displayName,
                signedAtUtc: $signedAt,
                signedTimezone: 'Europe/Berlin',
                snapshotVersion: 'v1',
                snapshotHashSha256: hash('sha256', $payload),
                snapshotPayloadJson: $payload,
                confirmationText: 'Ich bestaetige die Richtigkeit meiner Arbeitszeiten.',
                signatureMode: TimesheetSignatureMode::TypedName,
                signatureTypedName: $member->displayName,
            ));
        }
    }

    /**
     * @param list<string> $names
     *
     * @return list<SupportTagEntity>
     */
    private function seedSupportTags(array $names): array
    {
        $now = new \DateTimeImmutable('2026-06-15 08:00:00', new \DateTimeZone('UTC'));
        $tags = [];
        foreach ($names as $name) {
            $tag = new SupportTagEntity(
                id: Uuid::v7()->toRfc4122(),
                name: $name,
                slug: strtolower($name),
                createdAt: $now,
            );
            $this->entityManager->persist($tag);
            $tags[] = $tag;
        }
        $this->entityManager->flush();

        return $tags;
    }

    /**
     * @param list<SupportTagEntity> $tags
     */
    private function seedSupportTickets(
        UserId $reporterId,
        UserId $assignedAdminId,
        array $tags,
        int $fromIndex,
        int $toIndex,
    ): void {
        $now = new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('UTC'));
        for ($i = $fromIndex; $i <= $toIndex; ++$i) {
            $ticketId = Uuid::v7()->toRfc4122();
            $ticket = new SupportTicketEntity(
                id: $ticketId,
                ticketNumber: sprintf('SUP-2026-%04d', $i),
                category: SupportTicketCategory::Bug,
                urgency: SupportTicketUrgency::Normal,
                subject: sprintf('Support Ticket %02d', $i),
                description: sprintf('Beschreibung fuer Ticket %02d.', $i),
                reporterUserId: $reporterId,
                reporterNameSnapshot: 'Reporter Support',
                reporterRoleSnapshot: UserRole::Admin->value,
                contextCarrierId: null,
                contextFacilityId: null,
                contextFacilityName: null,
                contextRoute: '/facilities',
                createdAt: $now->modify(sprintf('+%d minutes', $i)),
            );
            $ticket->assignAdmin($assignedAdminId, $now);
            $this->entityManager->persist($ticket);

            foreach ($tags as $tag) {
                $this->entityManager->persist(new SupportTicketTagEntity($ticketId, $tag->getId()));
            }

            $this->entityManager->persist(new SupportTicketMessageEntity(
                id: Uuid::v7()->toRfc4122(),
                ticketId: $ticketId,
                authorUserId: $reporterId,
                authorNameSnapshot: 'Reporter Support',
                authorSide: SupportTicketMessageAuthorSide::Reporter,
                body: sprintf('Rueckfrage zu Ticket %02d.', $i),
                createdAt: $now->modify(sprintf('+%d minutes', $i + 1)),
            ));
            $this->entityManager->persist(new SupportTicketMessageEntity(
                id: Uuid::v7()->toRfc4122(),
                ticketId: $ticketId,
                authorUserId: $assignedAdminId,
                authorNameSnapshot: 'Admin Support',
                authorSide: SupportTicketMessageAuthorSide::Admin,
                body: sprintf('Antwort zu Ticket %02d.', $i),
                createdAt: $now->modify(sprintf('+%d minutes', $i + 2)),
            ));
        }

        $this->entityManager->flush();
    }

    private function seedNotifications(
        NotificationDispatcherInterface $dispatcher,
        UserId $recipientId,
        int $fromIndex,
        int $toIndex,
    ): void {
        $items = [];
        for ($i = $fromIndex; $i <= $toIndex; ++$i) {
            $items[] = new NotificationDispatchItem(
                recipientUserId: $recipientId,
                facilityId: null,
                type: NotificationType::SupportTicketAssigned,
                title: sprintf('Benachrichtigung %02d', $i),
                body: sprintf('Inhalt der Benachrichtigung %02d.', $i),
                actionUrl: '/admin/support',
            );
        }
        $dispatcher->dispatch(...$items);
    }

    private function seedCarrierFacilitiesWithLeadApproval(
        CarrierId $carrierId,
        UserId $approverUserId,
        LeadApproverManagerInterface $approverManager,
        int $fromIndex,
        int $toIndex,
    ): void {
        for ($i = $fromIndex; $i <= $toIndex; ++$i) {
            $facility = $this->createFacility(
                name: sprintf('Kita Liste %02d', $i),
                planningYear: 2026,
                carrierId: $carrierId,
            );
            $facility->setLeadApprovalRequired(true);
            $this->entityManager->flush();
            $approverManager->replaceApprovers($facility->getId(), [$approverUserId]);
        }
    }

    /**
     * @param list<StaffMemberRecord> $existing
     *
     * @return list<StaffMemberRecord>
     */
    private function seedFacilityStaffWithRuleProfiles(
        PlanningWorkspaceRepositoryInterface $workspaceRepo,
        FacilityId $facilityId,
        string $facilityName,
        int $totalCount,
        array $existing = [],
    ): array {
        $members = $this->seedFacilityStaff($workspaceRepo, $facilityId, $facilityName, $totalCount, $existing);
        $snapshot = $workspaceRepo->load($facilityId, 2026);
        self::assertNotNull($snapshot);

        $profiles = [];
        foreach ($members as $idx => $member) {
            $profiles[] = new EmployeeSchedulingProfileRecord(
                staffId: $member->id,
                earliestStartHour: 7,
                earliestStartMinute: 30,
                latestEndHour: 17,
                latestEndMinute: 0,
                assignedRuleTemplateIds: $idx % 2 === 0 ? ['tpl-n1-1', 'tpl-n1-3'] : ['tpl-n1-2'],
            );
        }

        $config = ($snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes())
            ->withEmployeeProfiles($profiles);
        $workspaceRepo->save($snapshot->withAutomationConfig($config));

        return $members;
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function seedDashboardPunchesAndRequests(
        FacilityId $facilityId,
        UserId $actorUserId,
        array $staffMembers,
    ): void {
        $today = new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('Europe/Berlin'));
        $calculator = new TrackedWorkTimeCalculator();
        foreach ($staffMembers as $idx => $member) {
            $record = new TimeRecordEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facilityId,
                staffId: $member->id,
                workDate: $today->setTime(0, 0, 0),
                now: $today,
            );
            $punchState = new PunchState(
                status: PunchSessionStatus::Working,
                segments: [new TimeInterval($today->setTime(8, 0, 0), null, $idx % 2 === 0 ? WorkLocation::Remote : WorkLocation::OnSite)],
                breaks: [],
            );
            $record->applyPunchTransition(
                newState: $punchState,
                calculation: $calculator->calculate($punchState->segments, $punchState->breaks, false, BreakCalculationMode::MinuteExact),
                now: $today,
            );
            $this->entityManager->persist($record);

            $this->entityManager->persist(new AbsenceRequestEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facilityId,
                staffId: $member->id,
                requestedByUserId: $actorUserId,
                type: AbsenceRequestType::Urlaub,
                startDate: new \DateTimeImmutable('2026-07-01'),
                endDate: new \DateTimeImmutable('2026-07-02'),
                createdAt: $today,
            ));
        }
        $this->entityManager->flush();
    }

    /**
     * @return list<FacilityId>
     */
    private function seedCockpitFacilitiesWithLeadsAndActivity(
        CarrierId $carrierId,
        PlanningWorkspaceRepositoryInterface $workspaceRepo,
        string $prefix,
        int $fromIndex,
        int $toIndex,
    ): array {
        $now = new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('UTC'));
        $facilityIds = [];

        for ($i = $fromIndex; $i <= $toIndex; ++$i) {
            $facilityName = sprintf('Kita %s %02d', $prefix, $i);
            $facility = $this->createFacility($facilityName, planningYear: 2026, carrierId: $carrierId);
            $lead = $this->createUser(
                email: sprintf('lead-%s-%02d@example.test', strtolower($prefix), $i),
                displayName: sprintf('Leitung %s %02d', $prefix, $i),
                plainPassword: self::PASSWORD,
                role: UserRole::Leitung,
                facilityId: $facility->getId(),
            );
            $staff = $this->seedFacilityStaff($workspaceRepo, $facility->getId(), $facilityName, 2);

            $this->entityManager->persist(new AbsenceRequestEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facility->getId(),
                staffId: $staff[0]->id,
                requestedByUserId: $lead->getId(),
                type: AbsenceRequestType::Urlaub,
                startDate: new \DateTimeImmutable('2026-07-01'),
                endDate: new \DateTimeImmutable('2026-07-02'),
                createdAt: $now,
            ));
            $this->entityManager->persist(new SickLeaveRecordEntity(
                id: Uuid::v7()->toRfc4122(),
                facilityId: $facility->getId(),
                staffId: $staff[1]->id,
                sickLeaveType: SickLeaveType::Karenztag,
                startDate: new \DateTimeImmutable('2026-06-15'),
                endDate: new \DateTimeImmutable('2026-06-15'),
                recordedByUserId: $lead->getId(),
                createdAt: $now,
            ));

            $facilityIds[] = $facility->getId();
        }
        $this->entityManager->flush();

        return $facilityIds;
    }
}
