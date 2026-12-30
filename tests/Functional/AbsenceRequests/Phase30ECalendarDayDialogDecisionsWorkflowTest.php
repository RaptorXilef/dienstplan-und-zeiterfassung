<?php

declare(strict_types=1);

namespace App\Tests\Functional\AbsenceRequests;

use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\Doctrine\SqlQueryCounter;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class Phase30ECalendarDayDialogDecisionsWorkflowTest extends DatabaseWebTestCase
{
    private const string PASSWORD = 'Phase30EPassword2027!';

    protected function tearDown(): void
    {
        if (static::getContainer()->has(SqlQueryCounter::class)) {
            /** @var SqlQueryCounter $counter */
            $counter = static::getContainer()->get(SqlQueryCounter::class);
            $counter->stop();
        }

        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testDayDetailDetectsMultiDay3TierConflictsAndEnforcesOverrideAndRedirect(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $now = new \DateTimeImmutable('2027-01-05 09:00:00', new \DateTimeZone('Europe/Berlin'));
        $clock->setNow($now);

        $carrier = $this->createCarrier('Traeger 30E');
        $facility = $this->createFacility('Kita 30E', FacilityType::Kita, 2027, $carrier->getId());

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaX = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Bereich X'));
        $areaY = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Bereich Y'));

        $s1 = StaffId::fromString('01950000-0000-7000-8000-00000030e001');
        $s2 = StaffId::fromString('01950000-0000-7000-8000-00000030e002');
        $s3 = StaffId::fromString('01950000-0000-7000-8000-00000030e003');
        $s4 = StaffId::fromString('01950000-0000-7000-8000-00000030e004');
        $s5 = StaffId::fromString('01950000-0000-7000-8000-00000030e005');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaX->getId(), $facility->getId(), 'Bereich X', 0),
                new FacilityAreaSummary($areaY->getId(), $facility->getId(), 'Bereich Y', 1),
            ],
            staffMembers: [
                new StaffMemberRecord($s1, 'Carla Offen', 'P-301', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
                new StaffMemberRecord($s2, 'Dora Belegt', 'P-302', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 1, true),
                new StaffMemberRecord($s3, 'Emil Frei', 'P-303', $areaY->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 2, true),
                new StaffMemberRecord($s4, 'Frieda Stunde', 'P-304', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 3, true),
                new StaffMemberRecord($s5, 'Greta Ablehnen', 'P-305', $areaY->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 4, true),
            ],
            weeks: [],
        ));

        $leitung = $this->createUser('leitung-30e@example.test', 'Leitung 30E', self::PASSWORD, UserRole::Leitung, facilityId: $facility->getId());
        $emp1 = $this->createUser('emp1-30e@example.test', 'Carla Offen', self::PASSWORD, UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $s1);

        /** @var AbsenceQuotaRuleRepositoryInterface $quotaRepo */
        $quotaRepo = static::getContainer()->get(AbsenceQuotaRuleRepositoryInterface::class);
        $quotaRepo->save(new AbsenceQuotaRuleEntity(
            id: '01950000-0000-7000-8000-00000030e101',
            facilityId: $facility->getId(),
            name: 'Hauslimit Global',
            startDate: null,
            endDate: null,
            maxPerArea: null,
            maxPerFacility: 3,
            isActive: true,
            createdAt: $now,
            scope: QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY,
        ));
        $quotaRepo->save(new AbsenceQuotaRuleEntity(
            id: '01950000-0000-7000-8000-00000030e102',
            facilityId: $facility->getId(),
            name: 'Standard Bereich',
            startDate: null,
            endDate: null,
            maxPerArea: 2,
            maxPerFacility: null,
            isActive: true,
            createdAt: $now,
            scope: QuotaRuleDefinition::SCOPE_GENERAL_AREA,
        ));
        $quotaRepo->save(new AbsenceQuotaRuleEntity(
            id: '01950000-0000-7000-8000-00000030e103',
            facilityId: $facility->getId(),
            name: 'Bereich X Oktober',
            startDate: new \DateTimeImmutable('2027-10-01'),
            endDate: new \DateTimeImmutable('2027-10-31'),
            maxPerArea: 1,
            maxPerFacility: null,
            isActive: true,
            createdAt: $now,
            scope: QuotaRuleDefinition::SCOPE_AREA_SPECIFIC,
            targetAreaId: $areaX->getId()->toString(),
        ));

        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);

        // Approved absence for $s2 in Bereich X ONLY on 2027-10-14 (NOT on 2027-10-12!)
        $approvedReq = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-00000030e201',
            facilityId: $facility->getId(),
            staffId: $s2,
            requestedByUserId: $leitung->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-10-14'),
            endDate: new \DateTimeImmutable('2027-10-14'),
            createdAt: $now,
        );
        $approvedReq->approve($leitung->getId(), 'Leitung 30E', $now);
        $absRepo->save($approvedReq);

        // Pending multi-day request for $s1 spanning 2027-10-12..2027-10-16 (clicked day 12.10. is free!)
        $pendingConflictId = '01950000-0000-7000-8000-00000030e202';
        $absRepo->save(new AbsenceRequestEntity(
            id: $pendingConflictId,
            facilityId: $facility->getId(),
            staffId: $s1,
            requestedByUserId: $emp1->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-10-12'),
            endDate: new \DateTimeImmutable('2027-10-16'),
            createdAt: $now,
        ));

        // Conflict-free pending request in Bereich Y on 2027-10-12
        $pendingFreeId = '01950000-0000-7000-8000-00000030e203';
        $absRepo->save(new AbsenceRequestEntity(
            id: $pendingFreeId,
            facilityId: $facility->getId(),
            staffId: $s3,
            requestedByUserId: $leitung->getId(),
            type: AbsenceRequestType::Azv,
            startDate: new \DateTimeImmutable('2027-10-12'),
            endDate: new \DateTimeImmutable('2027-10-12'),
            createdAt: $now,
        ));

        // Hourly pending request in Bereich X on 2027-10-12 (must never trigger quota conflict)
        $pendingHourlyId = '01950000-0000-7000-8000-00000030e204';
        $absRepo->save(new AbsenceRequestEntity(
            id: $pendingHourlyId,
            facilityId: $facility->getId(),
            staffId: $s4,
            requestedByUserId: $leitung->getId(),
            type: AbsenceRequestType::OvertimeReductionHourly,
            startDate: new \DateTimeImmutable('2027-10-12'),
            endDate: new \DateTimeImmutable('2027-10-12'),
            startHour: 8,
            startMinute: 0,
            endHour: 10,
            endMinute: 0,
            createdAt: $now,
        ));

        // Pending request to reject with reason
        $pendingRejectId = '01950000-0000-7000-8000-00000030e205';
        $absRepo->save(new AbsenceRequestEntity(
            id: $pendingRejectId,
            facilityId: $facility->getId(),
            staffId: $s5,
            requestedByUserId: $leitung->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-10-12'),
            endDate: new \DateTimeImmutable('2027-10-13'),
            createdAt: $now,
        ));
        $this->entityManager->flush();

        $this->loginUserWithMfa($leitung);

        // Ensure calendar template renders return context attributes.
        $calCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027&areaId='.$areaX->getId()->toString());
        self::assertResponseIsSuccessful();
        $dialogNode = $calCrawler->filter('#annual-calendar-day-dialog');
        self::assertSame('2027', $dialogNode->attr('data-annual-cal-year'));
        self::assertSame($areaX->getId()->toString(), $dialogNode->attr('data-annual-cal-area-id'));

        // Fetch day detail JSON for clicked day 2027-10-12 (no area filter).
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-10-12');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(4, $payload['pendingCount']);

        $entriesById = [];
        foreach ($payload['entries'] as $entry) {
            if (($entry['isPending'] ?? false) === true && is_string($entry['requestId'] ?? null)) {
                $entriesById[$entry['requestId']] = $entry;
            }
        }

        self::assertArrayHasKey($pendingConflictId, $entriesById);
        $conflictEntry = $entriesById[$pendingConflictId];
        self::assertSame('2027-10-12', $conflictEntry['startDateIso']);
        self::assertSame('2027-10-16', $conflictEntry['endDateIso']);
        self::assertSame('12.10.2027 - 16.10.2027', $conflictEntry['dateRangeLabel']);
        self::assertTrue($conflictEntry['canDecide']);
        self::assertSame('/facilities/'.$facility->getIdString().'/requests/'.$pendingConflictId.'/decide', $conflictEntry['decideUrl']);
        self::assertIsString($conflictEntry['csrfToken']);
        self::assertNotSame('', $conflictEntry['csrfToken']);
        self::assertTrue($conflictEntry['quotaEvaluation']['hasConflict']);
        self::assertCount(1, $conflictEntry['quotaEvaluation']['conflicts']);
        self::assertSame('2027-10-14', $conflictEntry['quotaEvaluation']['conflicts'][0]['dateIso']);
        self::assertSame('area_specific', $conflictEntry['quotaEvaluation']['conflicts'][0]['tier']);
        self::assertSame('Bereich X Oktober', $conflictEntry['quotaEvaluation']['conflicts'][0]['ruleName']);

        $freeEntry = $entriesById[$pendingFreeId];
        self::assertFalse($freeEntry['quotaEvaluation']['hasConflict']);
        self::assertTrue($freeEntry['canDecide']);

        $hourlyEntry = $entriesById[$pendingHourlyId];
        self::assertFalse($hourlyEntry['quotaEvaluation']['hasConflict']);
        self::assertSame('08:00-10:00', $hourlyEntry['hourlyWindow']);

        // 1. Direct approval WITH conflict WITHOUT confirm_quota_override MUST fail validation & stay Pending!
        $this->client->request('POST', $conflictEntry['decideUrl'], [
            '_token' => $conflictEntry['csrfToken'],
            'decision' => 'approve',
            'return_tab' => 'calendar',
            'return_year' => '2027',
            'return_area_id' => $areaX->getId()->toString(),
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027&areaId='.$areaX->getId()->toString());
        $this->entityManager->clear();
        self::assertSame(AbsenceRequestStatus::Pending, $absRepo->findById($pendingConflictId)?->getStatus());
        $this->client->followRedirect();
        self::assertStringContainsString('Kontingent-Warnung', (string) $this->client->getResponse()->getContent());

        // 2. Direct approval WITH conflict AND confirm_quota_override=1 MUST succeed and update calendar counts!
        $this->client->request('POST', $conflictEntry['decideUrl'], [
            '_token' => $conflictEntry['csrfToken'],
            'decision' => 'approve',
            'confirm_quota_override' => '1',
            'return_tab' => 'calendar',
            'return_year' => '2027',
            'return_area_id' => $areaX->getId()->toString(),
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027&areaId='.$areaX->getId()->toString());
        $this->entityManager->clear();
        $reloadedApproved = $absRepo->findById($pendingConflictId);
        self::assertSame(AbsenceRequestStatus::Approved, $reloadedApproved->getStatus());

        // 3. Direct approval WITHOUT conflict succeeds.
        $this->client->request('POST', $freeEntry['decideUrl'], [
            '_token' => $freeEntry['csrfToken'],
            'decision' => 'approve',
            'return_tab' => 'calendar',
            'return_year' => '2027',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027');
        $this->entityManager->clear();
        $reloadedFree = $absRepo->findById($pendingFreeId);
        self::assertNotNull($reloadedFree);
        self::assertSame(AbsenceRequestStatus::Approved, $reloadedFree->getStatus());

        // 4. Direct rejection WITH reason persists reason and redirects back to calendar.
        $rejectEntry = $entriesById[$pendingRejectId];
        $this->client->request('POST', $rejectEntry['decideUrl'], [
            '_token' => $rejectEntry['csrfToken'],
            'decision' => 'reject',
            'decision_reason' => 'Besetzung im Spaetdienst nicht gesichert.',
            'return_tab' => 'calendar',
            'return_year' => '2027',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027');
        $this->entityManager->clear();
        $reloadedRejected = $absRepo->findById($pendingRejectId);
        self::assertNotNull($reloadedRejected);
        self::assertSame(AbsenceRequestStatus::Rejected, $reloadedRejected->getStatus());
        self::assertSame('Besetzung im Spaetdienst nicht gesichert.', $reloadedRejected->getDecisionReason());

        // Verify updated calendar counts on 2027-10-12: 2 approved (conflict + free), 1 pending (hourly).
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-10-12');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $updatedPayload */
        $updatedPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $updatedPayload['approvedCount']);
        self::assertSame(1, $updatedPayload['pendingCount']);
    }

    public function testPlanerAreaIsolationLeadApprovalGuardAndO1QueryBudget(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $now = new \DateTimeImmutable('2027-01-05 09:00:00', new \DateTimeZone('Europe/Berlin'));
        $clock->setNow($now);

        $carrier = $this->createCarrier('Traeger 30E Security');
        $facility = $this->createFacility('Kita 30E Security', FacilityType::Kita, 2027, $carrier->getId());

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaX = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Bereich X'));
        $areaY = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Bereich Y'));

        $sLead = StaffId::fromString('01950000-0000-7000-8000-00000030e301');
        $sX1 = StaffId::fromString('01950000-0000-7000-8000-00000030e302');
        $sX2 = StaffId::fromString('01950000-0000-7000-8000-00000030e303');
        $sX3 = StaffId::fromString('01950000-0000-7000-8000-00000030e304');
        $sX4 = StaffId::fromString('01950000-0000-7000-8000-00000030e305');
        $sY = StaffId::fromString('01950000-0000-7000-8000-00000030e306');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaX->getId(), $facility->getId(), 'Bereich X', 0),
                new FacilityAreaSummary($areaY->getId(), $facility->getId(), 'Bereich Y', 1),
            ],
            staffMembers: [
                new StaffMemberRecord($sLead, 'Leitung Person', 'P-401', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
                new StaffMemberRecord($sX1, 'Staff X1', 'P-402', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 1, true),
                new StaffMemberRecord($sX2, 'Staff X2', 'P-403', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 2, true),
                new StaffMemberRecord($sX3, 'Staff X3', 'P-404', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 3, true),
                new StaffMemberRecord($sX4, 'Staff X4', 'P-405', $areaX->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 4, true),
                new StaffMemberRecord($sY, 'Staff Y', 'P-406', $areaY->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 5, true),
            ],
            weeks: [],
        ));

        $admin = $this->createUser('admin-30e@example.test', 'Admin 30E', self::PASSWORD, UserRole::SuperAdmin);
        $leitung = $this->createUser('lead-30e-sec@example.test', 'Leitung Sec', self::PASSWORD, UserRole::Leitung, facilityId: $facility->getId(), linkedStaffId: $sLead);
        $planerX = $this->createUser(
            'planer-x-30e@example.test',
            'Planer X',
            self::PASSWORD,
            UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaX->getId()],
        );
        $mitarbeiter = $this->createUser('emp-30e-sec@example.test', 'Emp Sec', self::PASSWORD, UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $sX1);

        // Enable mandatory lead approval chain with only $admin as approver (neither $leitung nor $planerX may approve $sLead).
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $managedFacility = $facilityRepo->findById($facility->getId());
        self::assertNotNull($managedFacility);
        $managedFacility->setLeadApprovalRequired(true);
        $facilityRepo->save($managedFacility);
        /** @var LeadApproverManagerInterface $approverManager */
        $approverManager = static::getContainer()->get(LeadApproverManagerInterface::class);
        $approverManager->replaceApprovers($facility->getId(), [$admin->getId()]);
        $this->entityManager->flush();

        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);

        $reqX1Id = '01950000-0000-7000-8000-00000030e401';
        $reqYId = '01950000-0000-7000-8000-00000030e402';
        $reqLeadId = '01950000-0000-7000-8000-00000030e403';

        $absRepo->save(new AbsenceRequestEntity(
            id: $reqX1Id,
            facilityId: $facility->getId(),
            staffId: $sX1,
            requestedByUserId: $leitung->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-11-10'),
            endDate: new \DateTimeImmutable('2027-11-12'),
            createdAt: $now,
        ));
        $absRepo->save(new AbsenceRequestEntity(
            id: $reqYId,
            facilityId: $facility->getId(),
            staffId: $sY,
            requestedByUserId: $leitung->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-11-10'),
            endDate: new \DateTimeImmutable('2027-11-12'),
            createdAt: $now,
        ));
        $absRepo->save(new AbsenceRequestEntity(
            id: $reqLeadId,
            facilityId: $facility->getId(),
            staffId: $sLead,
            requestedByUserId: $leitung->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-11-10'),
            endDate: new \DateTimeImmutable('2027-11-12'),
            createdAt: $now,
        ));
        $this->entityManager->flush();

        // 1. Area-restricted ROLE_PLANER cannot see $areaY request and gets canDecide=false / null tokens for all visible items.
        $this->loginUserWithMfa($planerX);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-11-10');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $planerPayload */
        $planerPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $planerEntriesById = [];
        foreach ($planerPayload['entries'] as $entry) {
            if (($entry['isPending'] ?? false) === true && is_string($entry['requestId'] ?? null)) {
                $planerEntriesById[$entry['requestId']] = $entry;
            }
        }
        self::assertArrayHasKey($reqX1Id, $planerEntriesById);
        self::assertFalse($planerEntriesById[$reqX1Id]['canDecide']);
        self::assertNull($planerEntriesById[$reqX1Id]['decideUrl']);
        self::assertNull($planerEntriesById[$reqX1Id]['csrfToken']);
        self::assertArrayNotHasKey($reqYId, $planerEntriesById);
        self::assertArrayHasKey($reqLeadId, $planerEntriesById);
        self::assertFalse($planerEntriesById[$reqLeadId]['canDecide']);
        self::assertNull($planerEntriesById[$reqLeadId]['decideUrl']);
        self::assertNull($planerEntriesById[$reqLeadId]['csrfToken']);

        // Forged POST /decide by ROLE_PLANER for out-of-area $reqYId -> 403!
        $forgedTokenY = $this->csrfTokenForActiveClientSession('absence_request_decide_'.$reqYId);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$reqYId.'/decide', [
            '_token' => $forgedTokenY,
            'decision' => 'approve',
        ]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // Forged POST /decide by ROLE_PLANER for in-area $reqX1Id -> 403!
        $forgedTokenX1 = $this->csrfTokenForActiveClientSession('absence_request_decide_'.$reqX1Id);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$reqX1Id.'/decide', [
            '_token' => $forgedTokenX1,
            'decision' => 'approve',
        ]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // 1b. ROLE_LEITUNG sees regular requests as decidable, but lead request with active chain has canDecide=false and POST returns 403.
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-11-10');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $leadPayload */
        $leadPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $leadEntriesById = [];
        foreach ($leadPayload['entries'] as $entry) {
            if (($entry['isPending'] ?? false) === true && is_string($entry['requestId'] ?? null)) {
                $leadEntriesById[$entry['requestId']] = $entry;
            }
        }
        self::assertTrue($leadEntriesById[$reqX1Id]['canDecide']);
        self::assertIsString($leadEntriesById[$reqX1Id]['csrfToken']);
        self::assertTrue($leadEntriesById[$reqYId]['canDecide']);
        self::assertFalse($leadEntriesById[$reqLeadId]['canDecide']);
        self::assertNull($leadEntriesById[$reqLeadId]['decideUrl']);
        self::assertNull($leadEntriesById[$reqLeadId]['csrfToken']);

        $forgedTokenLead = $this->csrfTokenForActiveClientSession('absence_request_decide_'.$reqLeadId);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$reqLeadId.'/decide', [
            '_token' => $forgedTokenLead,
            'decision' => 'approve',
        ]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // 2. ROLE_MITARBEITER gets 403 on day JSON and /decide.
        $this->loginUserWithMfa($mitarbeiter);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-11-10');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // 3. O(1) query budget check on GET /requests/calendar/day: 1 pending vs 4 pending on same day!
        $this->loginUserWithMfa($admin);
        /** @var SqlQueryCounter $counter */
        $counter = static::getContainer()->get(SqlQueryCounter::class);
        // Warmup request
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-11-10');
        self::assertResponseIsSuccessful();

        $counter->start();
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-11-10');
        $counter->stop();
        $queriesBefore = $counter->getCount();
        self::assertResponseIsSuccessful();

        foreach ([[$sX2, '404'], [$sX3, '405'], [$sX4, '406']] as [$staff, $suffix]) {
            $absRepo->save(new AbsenceRequestEntity(
                id: '01950000-0000-7000-8000-00000030e'.$suffix,
                facilityId: $facility->getId(),
                staffId: $staff,
                requestedByUserId: $leitung->getId(),
                type: AbsenceRequestType::Urlaub,
                startDate: new \DateTimeImmutable('2027-11-10'),
                endDate: new \DateTimeImmutable('2027-11-12'),
                createdAt: $now,
            ));
        }
        $this->entityManager->flush();

        $counter->start();
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-11-10');
        $counter->stop();
        $queriesAfter = $counter->getCount();
        self::assertResponseIsSuccessful();

        self::assertSame($queriesBefore, $queriesAfter, sprintf(
            'Expected O(1) query count on GET /requests/calendar/day (before=%d, after=%d).',
            $queriesBefore,
            $queriesAfter,
        ));
    }

    private function csrfTokenForActiveClientSession(string $tokenId): string
    {
        /** @var RequestStack $requestStack */
        $requestStack = static::getContainer()->get(RequestStack::class);
        $request = $this->client->getRequest();
        $session = $request->getSession();
        $requestStack->push($request);
        try {
            /** @var CsrfTokenManagerInterface $csrfManager */
            $csrfManager = static::getContainer()->get(CsrfTokenManagerInterface::class);
            $token = $csrfManager->getToken($tokenId)->getValue();
            $session->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }
}
