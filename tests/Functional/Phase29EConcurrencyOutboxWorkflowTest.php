<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Cancellation\DecideAbsenceCancellationCommand;
use App\AbsenceRequests\Application\Cancellation\DecideAbsenceCancellationHandler;
use App\AbsenceRequests\Application\DecideAbsenceRequest\DecideAbsenceRequestCommand;
use App\AbsenceRequests\Application\DecideAbsenceRequest\DecideAbsenceRequestHandler;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\RemoteWork\DecideRemoteWorkRequestCommand;
use App\AbsenceRequests\Application\RemoteWork\DecideRemoteWorkRequestHandler;
use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateCommand;
use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateHandler;
use App\AbsenceRequests\Application\SubmitAbsenceRequest\SubmitAbsenceRequestCommand;
use App\AbsenceRequests\Application\SubmitAbsenceRequest\SubmitAbsenceRequestHandler;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Application\TimeCorrection\DecideTimeCorrectionRequestCommand;
use App\AbsenceRequests\Application\TimeCorrection\DecideTimeCorrectionRequestHandler;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailOutboxStatus;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Infrastructure\Branding\DoctrineBrandLogoProvider;
use App\Facility\Infrastructure\Terminology\RequestTerminologyContextProvider;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Retention\ProcessAccountRetentionCommand;
use App\Identity\Application\Retention\ProcessAccountRetentionHandler;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\Notifications\Application\Mail\MailOutboxProcessor;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\MailOutboxRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Infrastructure\Concurrency\AdvisoryFileLockService;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleCommand;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleHandler;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\Doctrine\SqlQueryCounter;
use App\Tests\Support\MutableClock;
use App\WorkspaceStorage\Infrastructure\Persistence\DoctrineStaffHomeFacilityLookup;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Index;
use Doctrine\Migrations\AbstractMigration;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Uuid;

final class Phase29EConcurrencyOutboxWorkflowTest extends DatabaseWebTestCase
{
    private const string PASSWORD = 'Phase29EPassword2026!';

    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();
    }

    protected function tearDown(): void
    {
        CapturingMailSender::resetAndDisable();

        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }
        if (static::getContainer()->has(SqlQueryCounter::class)) {
            /** @var SqlQueryCounter $counter */
            $counter = static::getContainer()->get(SqlQueryCounter::class);
            $counter->stop();
        }

        parent::tearDown();
    }

    public function testS302ScopedWritesPreserveConcurrentEditsAcrossWeeksStaffAndConfig(): void
    {
        $facility = $this->createFacility('Kita Scoped Writes', FacilityType::Kita, 2026);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);

        $staffA = $this->makeStaffRecord('019e29e1-0000-7000-8000-000000000001', 'Anna Eins', 0);
        $staffB = $this->makeStaffRecord('019e29e1-0000-7000-8000-000000000002', 'Berta Zwei', 1);

        $week1 = new WeekScheduleRecord(
            weekNumber: 1,
            facilityDayNotices: [1 => 'Teamstart KW1'],
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0))]),
            ],
        );
        $week2 = new WeekScheduleRecord(
            weekNumber: 2,
            facilityDayNotices: [2 => 'Elternabend KW2'],
            employeeRows: [
                new EmployeeWeekRecord($staffB->id, [2 => new DayEntryRecord(2, new ShiftBlockRecord(7, 30, 15, 30))]),
            ],
        );

        // Seed initial year via initializeYearIfEmpty -> returns true once, false on second racing call!
        $shiftType = new ShiftTypeRecord('st-frueh', 'F', 'Fruehdienst', 7, 0, 15, 0, 0);
        $initialConfig = new AutomationConfigRecord(shiftTypes: [$shiftType]);
        self::assertTrue($scopedWriter->initializeYearIfEmpty($facility->getId(), 2026, [$staffA, $staffB], $initialConfig));
        self::assertFalse($scopedWriter->initializeYearIfEmpty($facility->getId(), 2026, [$staffA], null));

        // Save KW 1 and KW 2 independently via scoped saveWeek()
        $scopedWriter->saveWeek($facility->getId(), 2026, $week1);
        $scopedWriter->saveWeek($facility->getId(), 2026, $week2);

        // Mutate ONLY KW 1 -> KW 2, staff, and automation config must remain 100% untouched!
        $week1Updated = new WeekScheduleRecord(
            weekNumber: 1,
            facilityDayNotices: [1 => 'Aktualisiert KW1'],
            employeeRows: [
                new EmployeeWeekRecord($staffA->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 17, 0))]),
            ],
        );
        $scopedWriter->saveWeek($facility->getId(), 2026, $week1Updated);

        // Mutate ONLY staff roster -> KW 1, KW 2, and automation config must remain 100% untouched!
        $staffC = $this->makeStaffRecord('019e29e1-0000-7000-8000-000000000003', 'Clara Drei', 2);
        $scopedWriter->saveStaffMembers($facility->getId(), 2026, [$staffA, $staffB, $staffC]);

        // Mutate ONLY automation config -> KW 1, KW 2, and staff must remain 100% untouched!
        $shiftTypeLate = new ShiftTypeRecord('st-spaet', 'S', 'Spaetdienst', 10, 0, 18, 0, 1);
        $scopedWriter->saveAutomationConfig($facility->getId(), 2026, new AutomationConfigRecord(shiftTypes: [$shiftType, $shiftTypeLate]));

        $this->entityManager->clear();
        $reloaded = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloaded);
        self::assertCount(3, $reloaded->staffMembers);
        self::assertCount(2, $reloaded->weeks);
        self::assertSame('Aktualisiert KW1', $reloaded->weeks[0]->facilityDayNotices[1] ?? null);
        self::assertSame('Elternabend KW2', $reloaded->weeks[1]->facilityDayNotices[2] ?? null);
        self::assertNotNull($reloaded->automationConfig);
        self::assertCount(2, $reloaded->automationConfig->shiftTypes);

        // Test saveWeekWithRosterFallback on brand-new year 2027 without overwriting concurrent KW 2
        $week2027Kw1 = new WeekScheduleRecord(weekNumber: 1, facilityDayNotices: [1 => 'Neu 2027 KW1']);
        $week2027Kw2 = new WeekScheduleRecord(weekNumber: 2, facilityDayNotices: [1 => 'Neu 2027 KW2']);
        $scopedWriter->saveWeekWithRosterFallback($facility->getId(), 2027, $week2027Kw1, true, [$staffA, $staffB], $initialConfig);
        $scopedWriter->saveWeekWithRosterFallback($facility->getId(), 2027, $week2027Kw2, true, [$staffA], null);

        $this->entityManager->clear();
        $reloaded2027 = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($reloaded2027);
        self::assertCount(2, $reloaded2027->staffMembers, 'Second fallback save must NOT overwrite already-initialized staff.');
        self::assertCount(2, $reloaded2027->weeks, 'Both KW1 and KW2 must survive concurrent fallback saves.');
    }

    public function testS303DuplicateDecisionsRejectedIdempotentlyAcrossAllRequestStateMachines(): void
    {
        $this->setClock('2026-07-06 09:00:00');
        $facility = $this->createFacility('Kita State Machines', FacilityType::Kita, 2026);
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE facility SET time_tracking_enabled = 1 WHERE id = :id',
            ['id' => $facility->getIdString()],
        );
        $this->entityManager->refresh($facility);

        $staff = $this->makeStaffRecord('019e29e2-0000-7000-8000-000000000001', 'Mila Test', 0);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);
        $scopedWriter->initializeYearIfEmpty($facility->getId(), 2026, [$staff]);

        $leitung = $this->createUser('leitung-s303@example.test', 'Leitung S303', self::PASSWORD, UserRole::Leitung, $facility->getId());
        $employee = $this->createUser('emp-s303@example.test', 'Mila Test', self::PASSWORD, UserRole::Mitarbeiter, $facility->getId(), $staff->id);

        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable('2026-07-06 09:00:00', $utc);

        // 1) AbsenceRequest duplicate approval rejected cleanly
        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $absReq = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-07-13', $utc),
            endDate: new \DateTimeImmutable('2026-07-14', $utc),
            createdAt: $now,
        );
        $absRepo->save($absReq);

        /** @var DecideAbsenceRequestHandler $decideAbsHandler */
        $decideAbsHandler = static::getContainer()->get(DecideAbsenceRequestHandler::class);
        $decideAbsHandler->handle(new DecideAbsenceRequestCommand($facility->getId(), $absReq->getId(), DecideAbsenceRequestCommand::DECISION_APPROVE, null, $leitung));
        try {
            $decideAbsHandler->handle(new DecideAbsenceRequestCommand($facility->getId(), $absReq->getId(), DecideAbsenceRequestCommand::DECISION_APPROVE, null, $leitung));
            self::fail('Expected duplicate absence approval to throw AbsenceRequestsValidationException.');
        } catch (AbsenceRequestsValidationException) {
            self::addToAssertionCount(1);
        }

        // 2) Cancellation duplicate approval rejected cleanly
        $reloadedAbs = $absRepo->findById($absReq->getId());
        self::assertNotNull($reloadedAbs);
        $reloadedAbs->requestCancellation($now, 'Umgeplant');
        $absRepo->save($reloadedAbs);

        /** @var DecideAbsenceCancellationHandler $decideCancelHandler */
        $decideCancelHandler = static::getContainer()->get(DecideAbsenceCancellationHandler::class);
        $decideCancelHandler->handle(new DecideAbsenceCancellationCommand($facility->getId(), $absReq->getId(), DecideAbsenceCancellationCommand::DECISION_APPROVE, null, $leitung));
        try {
            $decideCancelHandler->handle(new DecideAbsenceCancellationCommand($facility->getId(), $absReq->getId(), DecideAbsenceCancellationCommand::DECISION_APPROVE, null, $leitung));
            self::fail('Expected duplicate cancellation approval to throw AbsenceRequestsValidationException.');
        } catch (AbsenceRequestsValidationException) {
            self::addToAssertionCount(1);
        }

        // 3) RemoteWork duplicate approval rejected cleanly
        /** @var RemoteWorkRequestRepositoryInterface $rwRepo */
        $rwRepo = static::getContainer()->get(RemoteWorkRequestRepositoryInterface::class);
        $rwReq = new RemoteWorkAuthorizationRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $employee->getId(),
            reason: 'Homeoffice',
            createdAt: $now,
        );
        $rwRepo->save($rwReq);

        /** @var DecideRemoteWorkRequestHandler $decideRwHandler */
        $decideRwHandler = static::getContainer()->get(DecideRemoteWorkRequestHandler::class);
        $decideRwHandler->handle(new DecideRemoteWorkRequestCommand($facility->getId(), $rwReq->getId(), DecideRemoteWorkRequestCommand::DECISION_APPROVE, null, $leitung));
        try {
            $decideRwHandler->handle(new DecideRemoteWorkRequestCommand($facility->getId(), $rwReq->getId(), DecideRemoteWorkRequestCommand::DECISION_APPROVE, null, $leitung));
            self::fail('Expected duplicate remote work approval to throw AbsenceRequestsValidationException.');
        } catch (AbsenceRequestsValidationException) {
            self::addToAssertionCount(1);
        }

        // 4) TimeCorrection duplicate approval rejected cleanly
        /** @var TimeCorrectionRequestRepositoryInterface $tcRepo */
        $tcRepo = static::getContainer()->get(TimeCorrectionRequestRepositoryInterface::class);
        $tcReq = new TimeCorrectionRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $employee->getId(),
            workDate: new \DateTimeImmutable('2026-07-06', $utc),
            proposedStartHour: 8,
            proposedStartMinute: 0,
            proposedEndHour: 16,
            proposedEndMinute: 0,
            proposedBreakMinutes: 30,
            reason: 'Stempel vergessen',
            createdAt: $now,
        );
        $tcRepo->save($tcReq);

        /** @var DecideTimeCorrectionRequestHandler $decideTcHandler */
        $decideTcHandler = static::getContainer()->get(DecideTimeCorrectionRequestHandler::class);
        $decideTcHandler->handle(new DecideTimeCorrectionRequestCommand($facility->getId(), $tcReq->getId(), DecideTimeCorrectionRequestCommand::DECISION_APPROVE, null, $leitung));
        try {
            $decideTcHandler->handle(new DecideTimeCorrectionRequestCommand($facility->getId(), $tcReq->getId(), DecideTimeCorrectionRequestCommand::DECISION_APPROVE, null, $leitung));
            self::fail('Expected duplicate time correction approval to throw AbsenceRequestsValidationException.');
        } catch (AbsenceRequestsValidationException) {
            self::addToAssertionCount(1);
        }

        // 5) RequestSickCertificate duplicate call rejected cleanly
        /** @var SickLeaveRecordRepositoryInterface $sickRepo */
        $sickRepo = static::getContainer()->get(SickLeaveRecordRepositoryInterface::class);
        $sickRecord = new SickLeaveRecordEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            sickLeaveType: SickLeaveType::Karenztag,
            startDate: new \DateTimeImmutable('2026-07-07', $utc),
            endDate: new \DateTimeImmutable('2026-07-07', $utc),
            recordedByUserId: $employee->getId(),
            note: null,
            createdAt: $now,
            source: SickLeaveRecordEntity::SOURCE_SELF_SERVICE,
        );
        $sickRepo->save($sickRecord);

        /** @var RequestSickCertificateHandler $certHandler */
        $certHandler = static::getContainer()->get(RequestSickCertificateHandler::class);
        $certHandler->handle(new RequestSickCertificateCommand($facility->getId(), $sickRecord->getId(), 'Bitte AU nachreichen', $leitung));
        try {
            $certHandler->handle(new RequestSickCertificateCommand($facility->getId(), $sickRecord->getId(), 'Nochmal', $leitung));
            self::fail('Expected duplicate sick certificate request to throw AbsenceRequestsValidationException.');
        } catch (AbsenceRequestsValidationException) {
            self::addToAssertionCount(1);
        }
    }

    public function testS308OutboxPoisonCapCorruptedRowIsolationDisabledImmediateFailAndInFlightLimit(): void
    {
        $utc = new \DateTimeZone('UTC');
        $this->setClock('2026-07-08 08:00:00');
        $now = new \DateTimeImmutable('2026-07-08 08:00:00', $utc);

        $carrierA = $this->createCarrier('Traeger Outbox A');
        $carrierB = $this->createCarrier('Traeger Outbox B');
        $facA = $this->createFacility('Kita Outbox A', FacilityType::Kita, 2026, $carrierA->getId());
        $facB = $this->createFacility('Kita Outbox B', FacilityType::Kita, 2026, $carrierB->getId());

        $configA = $this->seedMailConfig($facA->getIdString(), 'fac-a@example.org', rateLimitPerRun: 10, rateLimitPerHour: 2, rateLimitPerDay: 10);
        $configB = $this->seedMailConfig($facB->getIdString(), 'fac-b@example.org', rateLimitPerRun: 10, rateLimitPerHour: 10, rateLimitPerDay: 10);

        /** @var MailOutboxRepositoryInterface $outboxRepo */
        $outboxRepo = static::getContainer()->get(MailOutboxRepositoryInterface::class);
        /** @var MailOutboxProcessor $processor */
        $processor = static::getContainer()->get(MailOutboxProcessor::class);

        // 1) Poison-message cap: stale lock reaches Failed after maxAttempts=2 instead of looping forever!
        $poisonId = Uuid::v7()->toRfc4122();
        $outboxRepo->save(new MailOutboxEntity(
            id: $poisonId,
            mailConfigId: $configA->getId(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facA->getIdString(),
            recipientEmail: 'poison@example.org',
            recipientName: 'Poison',
            replyToEmail: null,
            subject: 'Poison Mail',
            bodyText: 'Body',
            bodyHtml: null,
            priority: MailOutboxPriority::Normal,
            now: $now,
            maxAttempts: 2,
        ));
        self::assertTrue($outboxRepo->tryClaimForProcessing($poisonId, $now));
        // Attempt 1 crashed -> reclaimStaleLocks puts it back to Pending (attempts=1 < 2)
        self::assertSame(1, $outboxRepo->reclaimStaleLocks($now->modify('+20 minutes'), $configA->getId()));
        $afterReclaim1 = $outboxRepo->findByIdFresh($poisonId);
        self::assertNotNull($afterReclaim1);
        self::assertSame(MailOutboxStatus::Pending, $afterReclaim1->getStatus());
        self::assertSame(1, $afterReclaim1->getAttempts());

        // Attempt 2 claimed and crashed -> reclaimStaleLocks MUST mark it permanently Failed (attempts=2 >= 2)!
        self::assertTrue($outboxRepo->tryClaimForProcessing($poisonId, $now->modify('+21 minutes')));
        self::assertSame(1, $outboxRepo->reclaimStaleLocks($now->modify('+40 minutes'), $configA->getId()));
        $afterReclaim2 = $outboxRepo->findByIdFresh($poisonId);
        self::assertNotNull($afterReclaim2);
        self::assertSame(MailOutboxStatus::Failed, $afterReclaim2->getStatus());
        self::assertSame(2, $afterReclaim2->getAttempts());

        // 2) Corrupted ciphertext row in Tenant A fails isolated while Tenant B still delivers!
        $corruptId = Uuid::v7()->toRfc4122();
        $outboxRepo->save(new MailOutboxEntity(
            id: $corruptId,
            mailConfigId: $configA->getId(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facA->getIdString(),
            recipientEmail: 'corrupt@example.org',
            recipientName: 'Corrupt',
            replyToEmail: null,
            subject: 'Will be corrupted',
            bodyText: 'Plaintext',
            bodyHtml: null,
            priority: MailOutboxPriority::Normal,
            now: $now,
        ));
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE mail_outbox SET subject = :corrupt WHERE id = :id',
            [
                'corrupt' => 'v2:'.base64_encode(str_repeat("\xFF", 48)),
                'id' => $corruptId,
            ],
        );
        $this->entityManager->clear();

        // 3) Fictional/non-routable recipient (.invalid) fails permanently on attempt 1 (no 5x retry!)
        $fictionalId = Uuid::v7()->toRfc4122();
        $outboxRepo->save(new MailOutboxEntity(
            id: $fictionalId,
            mailConfigId: $configB->getId(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facB->getIdString(),
            recipientEmail: 'fake.user@demo.invalid',
            recipientName: 'Fake User',
            replyToEmail: null,
            subject: 'Fictional Mail',
            bodyText: 'Should fail immediately',
            bodyHtml: null,
            priority: MailOutboxPriority::Normal,
            now: $now,
        ));

        // 4) Valid Tenant B mail MUST still be delivered despite Tenant A's corrupted row!
        $validTenantBId = Uuid::v7()->toRfc4122();
        $outboxRepo->save(new MailOutboxEntity(
            id: $validTenantBId,
            mailConfigId: $configB->getId(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facB->getIdString(),
            recipientEmail: 'tenantb@example.org',
            recipientName: 'Tenant B',
            replyToEmail: null,
            subject: 'Valid Tenant B Mail',
            bodyText: 'Delivered cleanly',
            bodyHtml: null,
            priority: MailOutboxPriority::Normal,
            now: $now,
        ));

        $this->setClock('2026-07-08 08:05:00');
        $summary = $processor->processGlobal(purge: false);
        self::assertSame(1, $summary->sent);
        self::assertSame(2, $summary->failed);
        self::assertSame(0, $summary->retried);

        $corruptStatus = $this->entityManager->getConnection()->fetchOne(
            'SELECT status FROM mail_outbox WHERE id = :id',
            ['id' => $corruptId],
        );
        self::assertSame('failed', $corruptStatus);

        $fictionalRow = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT status, attempts FROM mail_outbox WHERE id = :id',
            ['id' => $fictionalId],
        );
        self::assertIsArray($fictionalRow);
        self::assertSame('failed', $fictionalRow['status']);
        self::assertSame(1, (int) $fictionalRow['attempts']);

        $captured = CapturingMailSender::capturedMessages();
        self::assertCount(1, $captured);
        self::assertSame('tenantb@example.org', $captured[0]->toEmail);

        // 5) In-flight processing rows count against hourly rate limit, and advisory lock skips overlapping run!
        $inFlightId = Uuid::v7()->toRfc4122();
        $outboxRepo->save(new MailOutboxEntity(
            id: $inFlightId,
            mailConfigId: $configA->getId(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facA->getIdString(),
            recipientEmail: 'inflight@example.org',
            recipientName: 'InFlight',
            replyToEmail: null,
            subject: 'In Flight',
            bodyText: 'Body',
            bodyHtml: null,
            priority: MailOutboxPriority::Normal,
            now: new \DateTimeImmutable('2026-07-08 08:05:00', $utc),
        ));
        self::assertTrue($outboxRepo->tryClaimForProcessing($inFlightId, new \DateTimeImmutable('2026-07-08 08:05:00', $utc)));
        self::assertSame(1, $outboxRepo->countSentSince($configA->getId(), new \DateTimeImmutable('2026-07-08 07:05:00', $utc)));

        /** @var AdvisoryFileLockService $lockService */
        $lockService = static::getContainer()->get(AdvisoryFileLockService::class);
        $heldLock = $lockService->tryAcquire('mail_outbox_config_'.$configB->getId());
        self::assertNotNull($heldLock);
        try {
            $queuedUnderLockId = Uuid::v7()->toRfc4122();
            $outboxRepo->save(new MailOutboxEntity(
                id: $queuedUnderLockId,
                mailConfigId: $configB->getId(),
                scopeType: MailScopeType::Facility,
                scopeTargetId: $facB->getIdString(),
                recipientEmail: 'locked@example.org',
                recipientName: 'Locked',
                replyToEmail: null,
                subject: 'Locked',
                bodyText: 'Body',
                bodyHtml: null,
                priority: MailOutboxPriority::Normal,
                now: new \DateTimeImmutable('2026-07-08 08:05:00', $utc),
            ));
            $skippedRun = $processor->processConfig($configB->getId());
            self::assertSame(0, $skippedRun->claimed);
            self::assertSame(0, $skippedRun->sent);
        } finally {
            $heldLock->release();
        }
    }

    public function testS310AutoApprovedHourlyOvertimeEmitsSignatureChangeAuditAndSecondmentBlocksSubmission(): void
    {
        $utc = new \DateTimeZone('UTC');
        $this->setClock('2026-07-06 09:00:00');
        $carrier = $this->createCarrier('Traeger S310');
        $facA = $this->createFacility('Kita S310 A', FacilityType::Kita, 2026, $carrier->getId());
        $facB = $this->createFacility('Kita S310 B', FacilityType::Kita, 2026, $carrier->getId());
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE facility SET auto_approve_hourly_overtime_reduction = 1 WHERE id = :id',
            ['id' => $facA->getIdString()],
        );
        $this->entityManager->refresh($facA);

        $staff = $this->makeStaffRecord('019e29e3-0000-7000-8000-000000000001', 'Otto Mehrzeit', 0);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);
        $scopedWriter->initializeYearIfEmpty($facA->getId(), 2026, [$staff]);
        $scopedWriter->saveWeek($facA->getId(), 2026, new WeekScheduleRecord(
            weekNumber: 28,
            employeeRows: [
                new EmployeeWeekRecord($staff->id, [
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0)),
                    3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 0)),
                ]),
            ],
        ));

        $empUser = $this->createUser('otto-s310@example.test', 'Otto Mehrzeit', self::PASSWORD, UserRole::Mitarbeiter, $facA->getId(), $staff->id);

        // Sign July 2026 timesheet first so TimesheetSignatureChangeNotifier emits timesheet.modified_after_signature!
        /** @var TimesheetSignatureRepositoryInterface $sigRepo */
        $sigRepo = static::getContainer()->get(TimesheetSignatureRepositoryInterface::class);
        $sigRepo->save(new TimesheetSignatureEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facA->getId(),
            staffId: $staff->id,
            year: 2026,
            month: 7,
            signerUserId: $empUser->getId(),
            signerNameSnapshot: 'Otto Mehrzeit',
            signedAtUtc: new \DateTimeImmutable('2026-07-06 08:00:00', $utc),
            signedTimezone: 'Europe/Berlin',
            snapshotVersion: '1',
            snapshotHashSha256: str_repeat('a', 64),
            snapshotPayloadJson: '{}',
            confirmationText: 'Ich bestaetige die Richtigkeit meiner Arbeitszeiten.',
            signatureMode: TimesheetSignatureMode::TypedName,
            signatureTypedName: 'Otto Mehrzeit',
        ));

        // 1) Auto-approved hourly overtime reduction on 2026-07-07 MUST emit timesheet.modified_after_signature!
        /** @var SubmitAbsenceRequestHandler $submitHandler */
        $submitHandler = static::getContainer()->get(SubmitAbsenceRequestHandler::class);
        $autoApproved = $submitHandler->handle(new SubmitAbsenceRequestCommand(
            facilityId: $facA->getId(),
            type: AbsenceRequestType::OvertimeReductionHourly,
            startDateIso: '2026-07-07',
            endDateIso: '2026-07-07',
            startTime: '14:00',
            endTime: '16:00',
            employeeNote: null,
            actor: $empUser,
        ));
        self::assertSame(AbsenceRequestStatus::Approved, $autoApproved->getStatus());

        /** @var list<SecurityAuditLogEntity> $modifiedLogs */
        $modifiedLogs = $this->entityManager->getRepository(SecurityAuditLogEntity::class)->findBy([
            'action' => 'timesheet.modified_after_signature',
        ]);
        self::assertNotEmpty($modifiedLogs, 'Auto-approved hourly overtime reduction MUST emit timesheet.modified_after_signature.');

        // 2) Active outgoing secondment on 2026-07-08 blocks absence submission cleanly
        /** @var StaffSecondmentRepositoryInterface $secRepo */
        $secRepo = static::getContainer()->get(StaffSecondmentRepositoryInterface::class);
        $secRepo->save(new StaffSecondmentRecord(
            id: Uuid::v7()->toRfc4122(),
            carrierId: $carrier->getIdString(),
            sourceFacilityId: $facA->getIdString(),
            staffId: $staff->id->toString(),
            targetFacilityId: $facB->getIdString(),
            targetAreaId: null,
            startDate: '2026-07-08',
            endDate: '2026-07-08',
            createdByUserId: $empUser->getIdString(),
            createdAt: new \DateTimeImmutable('2026-07-06 08:30:00', $utc),
        ));

        try {
            $submitHandler->handle(new SubmitAbsenceRequestCommand(
                facilityId: $facA->getId(),
                type: AbsenceRequestType::Urlaub,
                startDateIso: '2026-07-08',
                endDateIso: '2026-07-08',
                startTime: null,
                endTime: null,
                employeeNote: null,
                actor: $empUser,
            ));
            self::fail('Expected outgoing secondment to block absence submission.');
        } catch (AbsenceRequestsValidationException $exception) {
            self::assertStringContainsString('Abordnung', $exception->getMessage());
        }
    }

    public function testS316RetentionPerUserIsolationLockingAndPostCommitResilience(): void
    {
        $utc = new \DateTimeZone('UTC');
        $this->setClock('2026-07-08 09:00:00');
        $now = new \DateTimeImmutable('2026-07-08 09:00:00', $utc);

        $facility = $this->createFacility('Kita Retention S316', FacilityType::Kita, 2026);
        $admin = $this->createUser('admin-s316@example.test', 'Admin S316', self::PASSWORD, UserRole::SuperAdmin);
        $userA = $this->createUser('aaa-fail@example.test', 'Aaa Fail User', self::PASSWORD, UserRole::Mitarbeiter, $facility->getId());
        $userB = $this->createUser('bbb-ok@example.test', 'Bbb Ok User', self::PASSWORD, UserRole::Mitarbeiter, $facility->getId());

        $pastDeactivated = new \DateTimeImmutable('2023-01-01 00:00:00', $utc);
        $pastDeletionDue = new \DateTimeImmutable('2026-01-01 00:00:00', $utc);
        $userA->deactivateWithLifecycle($pastDeactivated, 'Austritt', $pastDeletionDue);
        $userB->deactivateWithLifecycle($pastDeactivated, 'Austritt', $pastDeletionDue);
        $this->entityManager->flush();

        // 1) Advisory lock prevents overlapping retention run
        /** @var AdvisoryFileLockService $lockService */
        $lockService = static::getContainer()->get(AdvisoryFileLockService::class);
        /** @var ProcessAccountRetentionHandler $containerRetentionHandler */
        $containerRetentionHandler = static::getContainer()->get(ProcessAccountRetentionHandler::class);

        $held = $lockService->tryAcquire('account_retention');
        self::assertNotNull($held);
        try {
            $skipped = $containerRetentionHandler->handle(new ProcessAccountRetentionCommand(dryRun: false, source: 'cron_api', actor: null));
            self::assertTrue($skipped->skippedDueToLock);
            self::assertSame(0, $skipped->anonymizedCount);
        } finally {
            $held->release();
        }

        // 2) Per-user transaction isolation: User A throws inside passkey cleanup -> User A rolls back, User B STILL anonymizes!
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        /** @var UserPasskeyRepositoryInterface $realPasskeyRepo */
        $realPasskeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        /** @var PasswordResetTokenRepositoryInterface $resetRepo */
        $resetRepo = static::getContainer()->get(PasswordResetTokenRepositoryInterface::class);
        /** @var KioskDeviceEnrollmentRepositoryInterface $kioskRepo */
        $kioskRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        /** @var AvatarStorageService $avatarStorage */
        $avatarStorage = static::getContainer()->get(AvatarStorageService::class);
        /** @var SecurityAuditLogger $auditLogger */
        $auditLogger = static::getContainer()->get(SecurityAuditLogger::class);
        /** @var ClockInterface $clock */
        $clock = static::getContainer()->get(ClockInterface::class);

        $failingPasskeyRepo = new readonly class($realPasskeyRepo, $userA->getId()) implements UserPasskeyRepositoryInterface {
            public function __construct(
                private UserPasskeyRepositoryInterface $inner,
                private UserId $failingUserId,
            ) {
            }

            public function findById(string $id): ?UserPasskeyEntity
            {
                return $this->inner->findById($id);
            }

            public function findByUserId(UserId $userId): array
            {
                return $this->inner->findByUserId($userId);
            }

            public function countByUserId(UserId $userId): int
            {
                return $this->inner->countByUserId($userId);
            }

            public function countGroupedByUserId(): array
            {
                return $this->inner->countGroupedByUserId();
            }

            public function findByCredentialIdHash(string $credentialIdHash): ?UserPasskeyEntity
            {
                return $this->inner->findByCredentialIdHash($credentialIdHash);
            }

            public function save(UserPasskeyEntity $passkey): void
            {
                $this->inner->save($passkey);
            }

            public function delete(UserPasskeyEntity $passkey): void
            {
                $this->inner->delete($passkey);
            }

            public function deleteAllForUser(UserId $userId): int
            {
                if ($userId->equals($this->failingUserId)) {
                    throw new \RuntimeException('Simulated DB error on User A retention');
                }

                return $this->inner->deleteAllForUser($userId);
            }
        };

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            /** @param array<mixed, mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = $level.': '.$message;
            }
        };

        $isolatedHandler = new ProcessAccountRetentionHandler(
            userRepository: $userRepo,
            passkeyRepository: $failingPasskeyRepo,
            passwordResetTokenRepository: $resetRepo,
            kioskEnrollmentRepository: $kioskRepo,
            avatarStorage: $avatarStorage,
            auditLogger: $auditLogger,
            clock: $clock,
            entityManager: $this->entityManager,
            lockService: $lockService,
            logger: $logger,
        );

        $result = $isolatedHandler->handle(new ProcessAccountRetentionCommand(dryRun: false, source: 'cron_api', actor: $admin));
        self::assertSame(1, $result->failedCount);
        self::assertSame(1, $result->anonymizedCount);
        self::assertNotEmpty($logger->messages);

        $this->entityManager->clear();
        $reloadedA = $userRepo->findById($userA->getId());
        $reloadedB = $userRepo->findById($userB->getId());
        self::assertNotNull($reloadedA);
        self::assertNotNull($reloadedB);
        self::assertFalse($reloadedA->isAnonymized(), 'Failed User A must be rolled back cleanly.');
        self::assertTrue($reloadedB->isAnonymized(), 'User B must still be anonymized after User A failure.');

        // 3) Post-commit notification/audit error logs via PSR-3 without reverting committed approval!
        $staff = $this->makeStaffRecord('019e29e4-0000-7000-8000-000000000001', 'Resilienz Test', 0);
        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);
        $scopedWriter->initializeYearIfEmpty($facility->getId(), 2026, [$staff]);
        $leitung = $this->createUser('leitung-res@example.test', 'Leitung Res', self::PASSWORD, UserRole::Leitung, $facility->getId());

        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $req = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $admin->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-07-20', $utc),
            endDate: new \DateTimeImmutable('2026-07-20', $utc),
            createdAt: $now,
        );
        $absRepo->save($req);

        $throwingNotifier = new class implements NotificationDispatcherInterface {
            public function dispatch(NotificationDispatchItem ...$items): void
            {
                throw new \RuntimeException('Simulated post-commit notification outage');
            }
        };
        $throwingAudit = new class implements SecurityAuditRecorderInterface {
            public function recordAuditEvent(
                ?AuthenticatedActorInterface $actor,
                string $action,
                string $targetType,
                ?string $targetId = null,
                array $metadata = [],
            ): void {
                throw new \RuntimeException('Simulated post-commit audit outage');
            }
        };

        /** @var FacilityDirectoryInterface $facDir */
        $facDir = static::getContainer()->get(FacilityDirectoryInterface::class);
        /** @var WorkspaceAbsenceSupport $wsSupport */
        $wsSupport = static::getContainer()->get(WorkspaceAbsenceSupport::class);

        $resilientDecider = new DecideAbsenceRequestHandler(
            facilityDirectory: $facDir,
            absenceRequestRepository: $absRepo,
            workspaceSupport: $wsSupport,
            clock: $clock,
            notificationDispatcher: $throwingNotifier,
            auditRecorder: $throwingAudit,
            entityManager: $this->entityManager,
            logger: $logger,
        );

        $approved = $resilientDecider->handle(new DecideAbsenceRequestCommand($facility->getId(), $req->getId(), DecideAbsenceRequestCommand::DECISION_APPROVE, null, $leitung));
        self::assertSame(AbsenceRequestStatus::Approved, $approved->getStatus());
    }

    public function testS317MemoizedCachesInvalidateOnDoctrineClearAndFlush(): void
    {
        $carrier = $this->createCarrier('Traeger Cache S317');
        $facility = $this->createFacility('Kita Cache S317', FacilityType::Kita, 2026, $carrier->getId());
        $staff = $this->makeStaffRecord('019e29e5-0000-7000-8000-000000000001', 'Cache Staff', 0);

        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);
        $scopedWriter->initializeYearIfEmpty($facility->getId(), 2026, [$staff]);

        /** @var DoctrineStaffHomeFacilityLookup $homeLookup */
        $homeLookup = static::getContainer()->get(DoctrineStaffHomeFacilityLookup::class);
        /** @var DoctrineBrandLogoProvider $logoProvider */
        $logoProvider = static::getContainer()->get(DoctrineBrandLogoProvider::class);
        /** @var RequestTerminologyContextProvider $termProvider */
        $termProvider = static::getContainer()->get(RequestTerminologyContextProvider::class);
        /** @var RequestStack $requestStack */
        $requestStack = static::getContainer()->get(RequestStack::class);
        $requestStack->push(Request::create('/'));

        // Populate all 3 caches
        $homeBefore = $homeLookup->findByStaffId($staff->id);
        self::assertNotNull($homeBefore);
        self::assertSame($facility->getIdString(), $homeBefore->facilityId->toString());
        self::assertSame('Traeger Cache S317', $termProvider->carrierNameForFacilityId($facility->getId()));
        self::assertNull($logoProvider->forFacilityId($facility->getId())->facilityLogoUrl);

        // Mutate carrier name & flush -> Doctrine postFlush MUST clear RequestTerminologyContextProvider cache!
        $carrier->rename('Traeger Umbenannt S317', new \DateTimeImmutable('2026-07-08 10:00:00', new \DateTimeZone('UTC')));
        $this->entityManager->flush();
        self::assertSame('Traeger Umbenannt S317', $termProvider->carrierNameForFacilityId($facility->getId()));

        // Direct DB update on staff_members + em->clear() -> Doctrine onClear MUST clear DoctrineStaffHomeFacilityLookup!
        $otherFacility = $this->createFacility('Kita Cache Neu S317', FacilityType::Kita, 2026, $carrier->getId());
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE staff_members SET facility_id = :newFid WHERE staff_id = :sid',
            ['newFid' => $otherFacility->getIdString(), 'sid' => $staff->id->toString()],
        );
        $this->entityManager->clear();
        $homeAfter = $homeLookup->findByStaffId($staff->id);
        self::assertNotNull($homeAfter);
        self::assertSame($otherFacility->getIdString(), $homeAfter->facilityId->toString());

        $requestStack->pop();
    }

    public function testS319AndS320NewIndexesPublishBatchLookupAndSqliteMigrationDownParity(): void
    {
        $this->setClock('2026-07-06 09:00:00');
        $connection = $this->entityManager->getConnection();

        // 1) S3-19: Verify all 5 new Phase 29E indexes exist on the schema
        $expectedIndexes = [
            'staff_members' => 'idx_staff_members_staff_year',
            'staff_transfers' => 'idx_staff_transfers_target_staff',
            'app_user' => 'idx_app_user_facility_linked_staff',
            'security_audit_logs' => 'idx_audit_log_target',
        ];
        $schemaManager = $connection->createSchemaManager();
        foreach ($expectedIndexes as $table => $indexName) {
            $indexes = array_map(
                static fn (Index $idx): string => strtolower($idx->getObjectName()->getIdentifier()->getValue()),
                $schemaManager->introspectTableIndexesByUnquotedName($table),
            );
            self::assertContains($indexName, $indexes, sprintf('Expected index %s on table %s.', $indexName, $table));
        }
        $auditIndexes = array_map(
            static fn (Index $idx): string => strtolower($idx->getObjectName()->getIdentifier()->getValue()),
            $schemaManager->introspectTableIndexesByUnquotedName('security_audit_logs'),
        );
        self::assertContains('idx_audit_log_actor_occurred', $auditIndexes);

        // 2) S3-19: PublishWeekScheduleHandler uses a SINGLE batched app_user query regardless of staff count (0 N+1!)
        $facility = $this->createFacility('Kita Publish Batch', FacilityType::Kita, 2026);
        $leitung = $this->createUser('leitung-pub@example.test', 'Leitung Pub', self::PASSWORD, UserRole::Leitung, $facility->getId());

        /** @var ScopedWorkspaceWriterInterface $scopedWriter */
        $scopedWriter = static::getContainer()->get(ScopedWorkspaceWriterInterface::class);
        /** @var PublishWeekScheduleHandler $publishHandler */
        $publishHandler = static::getContainer()->get(PublishWeekScheduleHandler::class);
        /** @var SqlQueryCounter $queryCounter */
        $queryCounter = static::getContainer()->get(SqlQueryCounter::class);
        /** @var FacilityNotificationRecipientLookupInterface $recipientLookup */
        $recipientLookup = static::getContainer()->get(FacilityNotificationRecipientLookupInterface::class);

        $staffList = [];
        $rows = [];
        for ($i = 1; $i <= 8; ++$i) {
            $member = $this->makeStaffRecord(sprintf('019e29e6-0000-7000-8000-%012d', $i), 'Mitarbeiter '.$i, $i);
            $staffList[] = $member;
            $rows[] = new EmployeeWeekRecord($member->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0))]);
            $this->createUser(sprintf('emp-pub-%d@example.test', $i), 'Mitarbeiter '.$i, self::PASSWORD, UserRole::Mitarbeiter, $facility->getId(), $member->id);
        }
        $scopedWriter->initializeYearIfEmpty($facility->getId(), 2026, $staffList);
        $scopedWriter->saveWeek($facility->getId(), 2026, new WeekScheduleRecord(weekNumber: 28, employeeRows: $rows));

        // Verify batch lookup runs exactly 1 SELECT on app_user for all 8 staff IDs
        $queryCounter->start();
        $resolved = $recipientLookup->findUserIdsForLinkedStaffIds($facility->getId(), array_map(static fn (StaffMemberRecord $m): StaffId => $m->id, $staffList));
        $lookupSqls = $queryCounter->getQueries();
        $queryCounter->stop();
        self::assertCount(8, $resolved);
        self::assertCount(1, $lookupSqls, 'Batch linked-staff lookup must execute exactly 1 SQL query.');

        // Verify PublishWeekScheduleHandler executes <= 2 SELECTs against app_user (no 8x N+1 loop!)
        $queryCounter->start();
        $pubResult = $publishHandler->handle(new PublishWeekScheduleCommand($facility->getId(), 2026, 28, $leitung));
        $publishSqls = $queryCounter->getQueries();
        $queryCounter->stop();
        self::assertSame(8, $pubResult->notificationsCreated);
        $appUserSelects = array_values(array_filter(
            $publishSqls,
            static fn (string $sql): bool => str_contains(strtolower($sql), 'from app_user'),
        ));
        self::assertCount(1, $appUserSelects, 'Publishing for 8 staff members must execute only 1 SELECT on app_user.');

        // 3) S3-20: Version20261213140000::down() succeeds cleanly on SQLite!
        require_once dirname(__DIR__, 2).'/migrations/Version20261213011135.php';
        require_once dirname(__DIR__, 2).'/migrations/Version20261213140000.php';
        /** @var class-string<AbstractMigration> $m1Class */
        $m1Class = 'DoctrineMigrations\\Version20261213011135';
        /** @var class-string<AbstractMigration> $m2Class */
        $m2Class = 'DoctrineMigrations\\Version20261213140000';

        $sqliteConn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schemaManagerSqlite = $sqliteConn->createSchemaManager();
        $m1 = new $m1Class($sqliteConn, new NullLogger());
        $m1->up($schemaManagerSqlite->introspectSchema());
        foreach ($m1->getSql() as $query) {
            $sqliteConn->executeStatement($query->getStatement());
        }

        $m2 = new $m2Class($sqliteConn, new NullLogger());
        $m2->up($schemaManagerSqlite->introspectSchema());
        foreach ($m2->getSql() as $query) {
            $sqliteConn->executeStatement($query->getStatement());
        }

        // Verify up() created carriers & security_audit_logs
        self::assertTrue($schemaManagerSqlite->tablesExist(['carriers', 'permission_groups', 'security_audit_logs']));

        // Run down() on SQLite -> must succeed cleanly without MySQL DROP FOREIGN KEY syntax error!
        $m2Down = new $m2Class($sqliteConn, new NullLogger());
        $m2Down->down($schemaManagerSqlite->introspectSchema());
        foreach ($m2Down->getSql() as $query) {
            $sqliteConn->executeStatement($query->getStatement());
        }

        self::assertFalse($schemaManagerSqlite->tablesExist(['security_audit_logs']));
        self::assertFalse($schemaManagerSqlite->tablesExist(['carriers']));
        self::assertFalse($schemaManagerSqlite->tablesExist(['permission_groups']));
        self::assertFalse($schemaManagerSqlite->introspectSchema()->getTable('facility')->hasColumn('carrier_id'));
        self::assertFalse($schemaManagerSqlite->introspectSchema()->getTable('app_user')->hasColumn('carrier_id'));
        $sqliteConn->close();
    }

    private function setClock(string $utcDateTime): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable($utcDateTime, new \DateTimeZone('UTC')));
    }

    private function makeStaffRecord(string $id, string $name, int $sortOrder): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: StaffId::fromString($id),
            displayName: $name,
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 2.0,
            regenerationDays: 2.0,
            sortOrder: $sortOrder,
            isActive: true,
        );
    }

    private function seedMailConfig(
        string $facilityId,
        string $fromEmail,
        int $rateLimitPerRun,
        int $rateLimitPerHour,
        int $rateLimitPerDay,
    ): MailConfigurationEntity {
        /** @var MailConfigurationRepositoryInterface $configRepo */
        $configRepo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);

        $entity = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facilityId,
            isActive: true,
            globalFallbackAllowed: false,
            driver: MailDriverType::Smtp,
            fromEmail: $fromEmail,
            fromName: 'Kita Outbox Test',
            replyToEmail: null,
            settings: new MailTransportSettings(smtpHost: 'smtp.example.org', smtpPort: 587, smtpUsername: 'u'),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: 'p')),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: true,
            ),
            updatedByDisplayName: 'Test',
            now: new \DateTimeImmutable('2026-07-08 08:00:00', new \DateTimeZone('UTC')),
            rateLimitPerRun: $rateLimitPerRun,
            rateLimitPerHour: $rateLimitPerHour,
            rateLimitPerDay: $rateLimitPerDay,
        );
        $configRepo->save($entity);

        return $entity;
    }
}
