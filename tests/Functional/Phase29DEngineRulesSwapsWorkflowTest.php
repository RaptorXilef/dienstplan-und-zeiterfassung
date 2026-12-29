<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\DecideAbsenceRequest\DecideAbsenceRequestCommand;
use App\AbsenceRequests\Application\DecideAbsenceRequest\DecideAbsenceRequestHandler;
use App\AbsenceRequests\Application\TimeCorrection\DecideTimeCorrectionRequestCommand;
use App\AbsenceRequests\Application\TimeCorrection\DecideTimeCorrectionRequestHandler;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalService;
use App\ShiftPlanning\Application\ChangeProposal\SubmitShiftChangeProposalCommand;
use App\ShiftPlanning\Application\PublishMultipleWeeks\PublishMultipleWeeksCommand;
use App\ShiftPlanning\Application\PublishMultipleWeeks\PublishMultipleWeeksHandler;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleCommand;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleHandler;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Support\CapturingMailSender;
use Symfony\Component\Uid\Uuid;

/**
 * Dedicated Phase 29D functional regression suite covering:
 * S3-05, S3-06, S3-12, S3-14, S3-15.
 */
final class Phase29DEngineRulesSwapsWorkflowTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();
    }

    protected function tearDown(): void
    {
        CapturingMailSender::resetAndDisable();
        parent::tearDown();
    }

    public function testS305ShiftSwapCrossYearEmitsEesAuditAndRefusesOverwritingActiveSickLeave(): void
    {
        $facility = $this->createFacility('Kita Swap CrossYear S305', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Eins', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Zwei', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));

        $user1 = $this->createUser('ma1-29d@example.test', 'MA Eins', 'PassSwap1!', UserRole::Mitarbeiter, $facility->getId(), $ma1->id);
        $user2 = $this->createUser('ma2-29d@example.test', 'MA Zwei', 'PassSwap2!', UserRole::Mitarbeiter, $facility->getId(), $ma2->id);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snap2026 = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026);

        // 2026-12-30 = ISO 2026 KW 53 Wed (day 3); 2027-01-04 = ISO 2027 KW 1 Mon (day 1)
        $workspaceRepo->save($snap2026->withWeeks([
            new WeekScheduleRecord(53, employeeRows: [
                new EmployeeWeekRecord($ma1->id, [3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30))]),
            ]),
        ]));

        $snap2027 = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $snap2026->areas,
            staffMembers: $snap2026->staffMembers,
            weeks: [
                new WeekScheduleRecord(1, employeeRows: [
                    new EmployeeWeekRecord($ma2->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 17, 30))]),
                ]),
            ],
        );
        $workspaceRepo->save($snap2027);

        // Seed signed EES timesheets for MA1 (Dec 2026) and MA2 (Jan 2027)
        $this->seedTimesheetSignature($facility->getId(), $ma1->id, 2026, 12, $user1->getId(), 'MA Eins');
        $this->seedTimesheetSignature($facility->getId(), $ma2->id, 2027, 1, $user2->getId(), 'MA Zwei');
        $this->entityManager->flush();

        /** @var ShiftChangeProposalService $service */
        $service = static::getContainer()->get(ShiftChangeProposalService::class);

        $proposal = $service->submitProposal(new SubmitShiftChangeProposalCommand(
            facilityId: $facility->getId(),
            actor: $user1,
            type: ShiftChangeProposalType::ShiftSwap,
            workDateIso: '2026-12-30',
            initiatorStaffId: $ma1->id,
            partnerStaffId: $ma2->id,
            initiatorBlock1Start: '09:00',
            initiatorBlock1End: '17:30',
            partnerBlock1Start: '08:00',
            partnerBlock1End: '16:30',
            reason: 'Jahreswechsel Tausch',
            partnerWorkDateIso: '2027-01-04',
        ));
        self::assertSame(ShiftChangeProposalStatus::PendingPartner, $proposal->getStatus());

        // Partner accepts -> cross-year swap succeeds cleanly without crashing and saves BOTH years!
        $accepted = $service->acceptAsPartner($facility->getId(), $proposal->getId(), $user2);
        self::assertSame(ShiftChangeProposalStatus::Approved, $accepted->getStatus());

        $reloaded2026 = $workspaceRepo->load($facility->getId(), 2026);
        $reloaded2027 = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($reloaded2026);
        self::assertNotNull($reloaded2027);

        $ma1Dec30 = $this->findDayBlock($reloaded2026, 53, $ma1->id, 3);
        $ma2Jan04 = $this->findDayBlock($reloaded2027, 1, $ma2->id, 1);
        self::assertNotNull($ma1Dec30);
        self::assertSame(9, $ma1Dec30->startHour);
        self::assertNotNull($ma2Jan04);
        self::assertSame(8, $ma2Jan04->startHour);

        // Verify EES post-signature audit logs recorded for BOTH MA1 (2026-12) and MA2 (2027-01)
        $this->entityManager->clear();
        /** @var list<SecurityAuditLogEntity> $auditLogs */
        $auditLogs = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => 'timesheet.modified_after_signature',
        ]);
        $foundMa1Dec = false;
        $foundMa2Jan = false;
        foreach ($auditLogs as $log) {
            $meta = $log->getMetadata();
            if (($meta['staff_id'] ?? null) === $ma1->id->toString() && ($meta['year'] ?? null) === 2026 && ($meta['month'] ?? null) === 12) {
                $foundMa1Dec = true;
            }
            if (($meta['staff_id'] ?? null) === $ma2->id->toString() && ($meta['year'] ?? null) === 2027 && ($meta['month'] ?? null) === 1) {
                $foundMa2Jan = true;
            }
        }
        self::assertTrue($foundMa1Dec, 'Expected timesheet.modified_after_signature audit entry for MA1 Dec 2026.');
        self::assertTrue($foundMa2Jan, 'Expected timesheet.modified_after_signature audit entry for MA2 Jan 2027.');

        // Now verify active-absence protection: propose swap on 2026-02-02, then MA2 gets sick before accept -> refused!
        $snap2026Now = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026Now);
        $weeks2026 = $snap2026Now->weeks;
        $weeks2026[] = new WeekScheduleRecord(6, employeeRows: [
            new EmployeeWeekRecord($ma1->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0))]),
            new EmployeeWeekRecord($ma2->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 17, 0))]),
        ]);
        $workspaceRepo->save($snap2026Now->withWeeks($weeks2026));

        $swap2 = $service->submitProposal(new SubmitShiftChangeProposalCommand(
            facilityId: $facility->getId(),
            actor: $user1,
            type: ShiftChangeProposalType::ShiftSwap,
            workDateIso: '2026-02-02',
            initiatorStaffId: $ma1->id,
            partnerStaffId: $ma2->id,
            initiatorBlock1Start: '09:00',
            initiatorBlock1End: '17:00',
            partnerBlock1Start: '08:00',
            partnerBlock1End: '16:00',
            reason: 'Test Krank Schutz',
        ));

        // MA2 becomes sick on 2026-02-02 after submission
        $snapBeforeAccept = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapBeforeAccept);
        $updatedWeeks = [];
        foreach ($snapBeforeAccept->weeks as $w) {
            if ($w->weekNumber === 6) {
                $updatedWeeks[] = new WeekScheduleRecord(6, employeeRows: [
                    new EmployeeWeekRecord($ma1->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0))]),
                    new EmployeeWeekRecord($ma2->id, [1 => new DayEntryRecord(1, null, dayNote: 'Krank mit Attest')]),
                ]);
            } else {
                $updatedWeeks[] = $w;
            }
        }
        $workspaceRepo->save($snapBeforeAccept->withWeeks($updatedWeeks));

        try {
            $service->acceptAsPartner($facility->getId(), $swap2->getId(), $user2);
            self::fail('Expected ScheduleInputValidationException when partner has active sick leave.');
        } catch (ScheduleInputValidationException $e) {
            self::assertStringContainsString('Abwesenheit/Krankmeldung', $e->getMessage());
        }
    }

    public function testS306AndS314AreaScopedPlanerPublishIsolationAndBundledCustomCodeEmail(): void
    {
        $carrier = $this->createCarrier('Traeger S306');
        $facility = $this->createFacility('Kita Area Publish S306', FacilityType::Kita, 2026, $carrier->getId());
        $areaA = AreaId::fromString(Uuid::v7()->toRfc4122());
        $areaB = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaA, 'Bereich A', 1);
        $facility->addArea($areaB, 'Bereich B', 2);
        $facility->setSchedulePublishEmailScopeOverride(SchedulePublishEmailScope::OwnArea);
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig($carrier->getId());

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'Anna Bereich A', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0, areaId: $areaA));
        $staffA2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'Clara Bereich A', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0, areaId: $areaA));
        $staffB = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'Berta Bereich B', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0, areaId: $areaB));

        $userA = $this->createUser('staff-a-29d@example.org', 'Anna Bereich A', 'PassAreaA1!', UserRole::Mitarbeiter, $facility->getId(), $staffA->id);
        $userB = $this->createUser('staff-b-29d@example.org', 'Berta Bereich B', 'PassAreaB1!', UserRole::Mitarbeiter, $facility->getId(), $staffB->id);
        $planerA = $this->createUser('planer-a-29d@example.test', 'Planer A', 'PassPlanerA1!', UserRole::Planer, $facility->getId(), null, [$areaA]);
        $planerB = $this->createUser('planer-b-29d@example.test', 'Planer B', 'PassPlanerB1!', UserRole::Planer, $facility->getId(), null, [$areaB]);

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedUserA = $userRepo->findById($userA->getId());
        self::assertNotNull($managedUserA);
        $managedUserA->setMailPreferences(new UserMailPreferences(
            receiveNotificationEmails: true,
            receiveRequestDecisionEmails: true,
            receiveOwnScheduleChangeEmails: true,
            receiveSchedulePublishEmail: true,
        ));
        $userRepo->save($managedUserA);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $customCode = new ScheduleCodeDefinition(
            id: 'code-sek-29d',
            code: 'SEK',
            fullName: 'Sonderkur Geheim',
            effect: ScheduleCodeEffect::PaidNeutralDay,
            isSensitive: true,
        );

        // KW 10 (single-week scoped publish) + KW 11 & KW 12 (bulk scoped publish + custom code email)
        $workspaceRepo->save(
            $snapshot
                ->withScheduleCodeTemplates([$customCode])
                ->withWeeks([
                    new WeekScheduleRecord(10, facilityDayNotices: [2 => 'Unveroeffentlichte Hausinfo'], employeeRows: [
                        new EmployeeWeekRecord($staffA->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), autoGenerated: true)]),
                        new EmployeeWeekRecord($staffB->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 17, 0), autoGenerated: true)]),
                    ]),
                    new WeekScheduleRecord(11, employeeRows: [
                        new EmployeeWeekRecord($staffA->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), autoGenerated: true)]),
                        new EmployeeWeekRecord($staffA2->id, [1 => new DayEntryRecord(1, null, dayNote: 'SEK', autoGenerated: true)]),
                        new EmployeeWeekRecord($staffB->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 17, 0), autoGenerated: true)]),
                    ]),
                    new WeekScheduleRecord(12, employeeRows: [
                        new EmployeeWeekRecord($staffA->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), autoGenerated: true)]),
                        new EmployeeWeekRecord($staffA2->id, [1 => new DayEntryRecord(1, null, dayNote: 'SEK', autoGenerated: true)]),
                        new EmployeeWeekRecord($staffB->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 17, 0), autoGenerated: true)]),
                    ]),
                ]),
        );

        /** @var PublishWeekScheduleHandler $publishSingle */
        $publishSingle = static::getContainer()->get(PublishWeekScheduleHandler::class);

        // 1. Planer A publishes KW 10 -> ONLY Area A is frozen in publishedSnapshot; Area B & notices stay unpublished!
        $resA = $publishSingle->handle(new PublishWeekScheduleCommand($facility->getId(), 2026, 10, $planerA));
        self::assertFalse($resA->alreadyPublishedNoChanges);
        self::assertSame(1, $resA->notificationsCreated);

        $afterA = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterA);
        $kw10AfterA = $this->findWeek($afterA, 10);
        self::assertNotNull($kw10AfterA);
        self::assertTrue($kw10AfterA->isPublished());
        self::assertNotNull($kw10AfterA->publishedSnapshot);
        self::assertSame([], $kw10AfterA->publishedSnapshot->facilityDayNotices);
        self::assertCount(1, $kw10AfterA->publishedSnapshot->employeeRows);
        self::assertTrue($kw10AfterA->publishedSnapshot->employeeRows[0]->staffId->equals($staffA->id));

        // Foreign Area B draft row still retains autoGenerated === true!
        $draftRowB = $this->findRow($kw10AfterA->employeeRows, $staffB->id);
        self::assertNotNull($draftRowB);
        self::assertTrue($draftRowB->days[1]->autoGenerated);

        // Staff B received ZERO notifications so far
        $notifsB = $this->entityManager->getRepository(NotificationEntity::class)->findBy(['recipientUserId' => $userB->getIdString()]);
        self::assertCount(0, $notifsB);

        // Planer A publishing KW 10 again -> no-op (Area B draft changes do not belong to Planer A!)
        $resARepeat = $publishSingle->handle(new PublishWeekScheduleCommand($facility->getId(), 2026, 10, $planerA));
        self::assertTrue($resARepeat->alreadyPublishedNoChanges);

        // 2. Planer B now publishes KW 10 -> Area B row IS added to publishedSnapshot AND Staff B receives notification!
        $resB = $publishSingle->handle(new PublishWeekScheduleCommand($facility->getId(), 2026, 10, $planerB));
        self::assertFalse($resB->alreadyPublishedNoChanges);
        self::assertSame(1, $resB->notificationsCreated);

        $afterB = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterB);
        $kw10AfterB = $this->findWeek($afterB, 10);
        self::assertNotNull($kw10AfterB?->publishedSnapshot);
        self::assertCount(2, $kw10AfterB->publishedSnapshot->employeeRows);

        $notifsBAfter = $this->entityManager->getRepository(NotificationEntity::class)->findBy(['recipientUserId' => $userB->getIdString()]);
        self::assertCount(1, $notifsBAfter);

        // 3. Bulk publish KW 11 & KW 12 by Planer A -> Area B stays unpublished AND bundled email receives custom scheduleCodeTemplates!
        $this->drainMailOutbox();
        CapturingMailSender::clearCaptured();
        /** @var PublishMultipleWeeksHandler $publishBulk */
        $publishBulk = static::getContainer()->get(PublishMultipleWeeksHandler::class);
        $bulkRes = $publishBulk->handle(new PublishMultipleWeeksCommand($facility->getId(), ['2026-W11', '2026-W12'], $planerA));
        self::assertCount(2, $bulkRes->publishedWeeks);

        $afterBulk = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($afterBulk);
        $kw11 = $this->findWeek($afterBulk, 11);
        self::assertNotNull($kw11?->publishedSnapshot);
        // Area A has 2 staff (staffA + staffA2); Area B (staffB) MUST NOT be in publishedSnapshot!
        self::assertCount(2, $kw11->publishedSnapshot->employeeRows);
        self::assertNull($this->findRow($kw11->publishedSnapshot->employeeRows, $staffB->id));

        $this->drainMailOutbox();
        $sent = CapturingMailSender::capturedMessages();
        self::assertNotEmpty($sent);
        $combinedMailBody = $sent[0]->textBody."\n".$sent[0]->htmlBody;
        // Custom PaidNeutralDay/sensitive code 'SEK' on colleague Clara is recognized via $snapshot->scheduleCodeTemplates and masked as 'Abwesend'!
        self::assertStringContainsString('Abwesend', $combinedMailBody);
        self::assertStringNotContainsString('SEK', $combinedMailBody);
    }

    public function testS312DecideAbsenceRequestRejectsOverlappingApprovedAbsenceAndSickLeave(): void
    {
        $facility = $this->createFacility('Kita Overlap S312', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Overlap', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $userStaff = $this->createUser('ma-overlap@example.test', 'MA Overlap', 'PassOver1!', UserRole::Mitarbeiter, $facility->getId(), $staff->id);
        $leitung = $this->createUser('leitung-overlap@example.test', 'Leitung Overlap', 'PassLeit1!', UserRole::Leitung, $facility->getId());

        $utc = new \DateTimeZone('UTC');
        $req1 = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $userStaff->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-06-08', $utc),
            endDate: new \DateTimeImmutable('2026-06-10', $utc),
        );
        $req2 = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $userStaff->getId(),
            type: AbsenceRequestType::Azv,
            startDate: new \DateTimeImmutable('2026-06-09', $utc),
            endDate: new \DateTimeImmutable('2026-06-11', $utc),
        );
        $req3 = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $userStaff->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-06-15', $utc),
            endDate: new \DateTimeImmutable('2026-06-16', $utc),
        );
        $sick = new SickLeaveRecordEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            sickLeaveType: SickLeaveType::KrankMitAttest,
            startDate: new \DateTimeImmutable('2026-06-15', $utc),
            endDate: new \DateTimeImmutable('2026-06-15', $utc),
            recordedByUserId: $leitung->getId(),
        );
        $this->entityManager->persist($req1);
        $this->entityManager->persist($req2);
        $this->entityManager->persist($req3);
        $this->entityManager->persist($sick);
        $this->entityManager->flush();

        /** @var DecideAbsenceRequestHandler $decideHandler */
        $decideHandler = static::getContainer()->get(DecideAbsenceRequestHandler::class);

        // 1. Approving req1 succeeds
        $decideHandler->handle(new DecideAbsenceRequestCommand($facility->getId(), $req1->getId(), DecideAbsenceRequestCommand::DECISION_APPROVE, null, $leitung));

        // 2. Approving overlapping req2 fails cleanly
        try {
            $decideHandler->handle(new DecideAbsenceRequestCommand($facility->getId(), $req2->getId(), DecideAbsenceRequestCommand::DECISION_APPROVE, null, $leitung));
            self::fail('Expected AbsenceRequestsValidationException on overlapping approved absence.');
        } catch (AbsenceRequestsValidationException $e) {
            self::assertStringContainsString('genehmigter Antrag', $e->getMessage());
        }

        // 3. Approving req3 overlapping with active SickLeaveRecord fails cleanly
        try {
            $decideHandler->handle(new DecideAbsenceRequestCommand($facility->getId(), $req3->getId(), DecideAbsenceRequestCommand::DECISION_APPROVE, null, $leitung));
            self::fail('Expected AbsenceRequestsValidationException on overlapping sick leave.');
        } catch (AbsenceRequestsValidationException $e) {
            self::assertStringContainsString('Krankmeldung', $e->getMessage());
        }
    }

    public function testS315OvernightTimeCorrectionNotifiesBothStartAndSpilloverSignedMonthsIncludingYearRollover(): void
    {
        $facility = $this->createFacility('Kita Overnight EES S315', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Nachtdienst', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $userStaff = $this->createUser('ma-night@example.test', 'MA Nachtdienst', 'PassNight1!', UserRole::Mitarbeiter, $facility->getId(), $staff->id);
        $leitung = $this->createUser('leitung-night@example.test', 'Leitung Nacht', 'PassNightL1!', UserRole::Leitung, $facility->getId());

        // Seed 2027 workspace too so Dec 31 -> Jan 1 year rollover works end-to-end
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snap2026 = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snap2026);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $snap2026->areas,
            staffMembers: $snap2026->staffMembers,
            weeks: [],
        ));

        // Seed active EES signatures for Mar 2026, Apr 2026, Dec 2026, Jan 2027
        $this->seedTimesheetSignature($facility->getId(), $staff->id, 2026, 3, $userStaff->getId(), 'MA Nachtdienst');
        $this->seedTimesheetSignature($facility->getId(), $staff->id, 2026, 4, $userStaff->getId(), 'MA Nachtdienst');
        $this->seedTimesheetSignature($facility->getId(), $staff->id, 2026, 12, $userStaff->getId(), 'MA Nachtdienst');
        $this->seedTimesheetSignature($facility->getId(), $staff->id, 2027, 1, $userStaff->getId(), 'MA Nachtdienst');

        $utc = new \DateTimeZone('UTC');
        // 1. Mar 31 22:00 -> Apr 1 06:00
        $corrMarApr = new TimeCorrectionRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $userStaff->getId(),
            workDate: new \DateTimeImmutable('2026-03-31', $utc),
            proposedStartHour: 22,
            proposedStartMinute: 0,
            proposedEndHour: 6,
            proposedEndMinute: 0,
            proposedBreakMinutes: 30,
            reason: 'Nachtschicht Monatswechsel',
            proposedEndsNextDay: true,
        );
        // 2. Dec 31 22:00 -> Jan 1 06:00 (year rollover!)
        $corrDecJan = new TimeCorrectionRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $userStaff->getId(),
            workDate: new \DateTimeImmutable('2026-12-31', $utc),
            proposedStartHour: 22,
            proposedStartMinute: 0,
            proposedEndHour: 6,
            proposedEndMinute: 0,
            proposedBreakMinutes: 30,
            reason: 'Silvester Nachtschicht',
            proposedEndsNextDay: true,
        );
        $this->entityManager->persist($corrMarApr);
        $this->entityManager->persist($corrDecJan);
        $this->entityManager->flush();

        /** @var DecideTimeCorrectionRequestHandler $handler */
        $handler = static::getContainer()->get(DecideTimeCorrectionRequestHandler::class);
        $handler->handle(new DecideTimeCorrectionRequestCommand($facility->getId(), $corrMarApr->getId(), DecideTimeCorrectionRequestCommand::DECISION_APPROVE, null, $leitung));
        $handler->handle(new DecideTimeCorrectionRequestCommand($facility->getId(), $corrDecJan->getId(), DecideTimeCorrectionRequestCommand::DECISION_APPROVE, null, $leitung));

        $this->entityManager->clear();
        /** @var list<SecurityAuditLogEntity> $auditLogs */
        $auditLogs = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => 'timesheet.modified_after_signature',
        ]);

        $notifiedYm = [];
        $spilloverYm = [];
        foreach ($auditLogs as $log) {
            $meta = $log->getMetadata();
            if (($meta['staff_id'] ?? null) === $staff->id->toString() && isset($meta['year'], $meta['month'])) {
                $ym = sprintf('%d-%02d', (int) $meta['year'], (int) $meta['month']);
                $notifiedYm[$ym] = true;
                if (($meta['overnight_spillover'] ?? false) === true && ($meta['cascaded'] ?? true) === false) {
                    $spilloverYm[$ym] = true;
                }
            }
        }

        self::assertArrayHasKey('2026-03', $notifiedYm);
        self::assertArrayHasKey('2026-04', $notifiedYm);
        self::assertArrayHasKey('2026-12', $notifiedYm);
        self::assertArrayHasKey('2027-01', $notifiedYm);
        self::assertArrayHasKey('2026-04', $spilloverYm, 'Expected direct overnight_spillover EES notification for Apr 2026.');
        self::assertArrayHasKey('2027-01', $spilloverYm, 'Expected direct overnight_spillover EES notification for Jan 2027 across year rollover.');
    }

    private function seedTimesheetSignature(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        UserId $signerUserId,
        string $signerName,
    ): void {
        $sig = new TimesheetSignatureEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facilityId,
            staffId: $staffId,
            year: $year,
            month: $month,
            signerUserId: $signerUserId,
            signerNameSnapshot: $signerName,
            signedAtUtc: new \DateTimeImmutable('2026-01-15 12:00:00', new \DateTimeZone('UTC')),
            signedTimezone: TimesheetSignatureEntity::DEFAULT_TIMEZONE,
            snapshotVersion: TimesheetSignatureEntity::CURRENT_SNAPSHOT_VERSION,
            snapshotHashSha256: hash('sha256', sprintf('%s-%d-%d', $staffId->toString(), $year, $month)),
            snapshotPayloadJson: '{}',
            confirmationText: 'Ich bestaetige die Richtigkeit.',
            signatureMode: TimesheetSignatureMode::TypedName,
            signatureTypedName: $signerName,
        );
        $this->entityManager->persist($sig);
    }

    private function seedActiveCarrierMailConfig(CarrierId $carrierId): void
    {
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);

        $config = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: MailScopeType::Carrier,
            scopeTargetId: $carrierId->toString(),
            isActive: true,
            globalFallbackAllowed: true,
            driver: MailDriverType::Smtp,
            fromEmail: 'noreply@example.org',
            fromName: 'Dienstplan Test',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.example.org',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: 'noreply@example.org',
            ),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: 'secret-pass')),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: false,
            ),
            updatedByDisplayName: 'Test Seed',
            now: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
        );
        $repo->save($config);
    }

    private function findWeek(WorkspaceSnapshot $snapshot, int $weekNumber): ?WeekScheduleRecord
    {
        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber === $weekNumber) {
                return $week;
            }
        }

        return null;
    }

    /**
     * @param list<EmployeeWeekRecord> $rows
     */
    private function findRow(array $rows, StaffId $staffId): ?EmployeeWeekRecord
    {
        foreach ($rows as $row) {
            if ($row->staffId->equals($staffId)) {
                return $row;
            }
        }

        return null;
    }

    private function findDayBlock(WorkspaceSnapshot $snapshot, int $weekNumber, StaffId $staffId, int $dayOfWeek): ?ShiftBlockRecord
    {
        $week = $this->findWeek($snapshot, $weekNumber);
        if ($week === null) {
            return null;
        }
        $row = $this->findRow($week->employeeRows, $staffId);

        return $row?->days[$dayOfWeek]->block1 ?? null;
    }
}
