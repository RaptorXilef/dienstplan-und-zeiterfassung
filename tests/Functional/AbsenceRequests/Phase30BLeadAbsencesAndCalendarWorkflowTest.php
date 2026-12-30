<?php

declare(strict_types=1);

namespace App\Tests\Functional\AbsenceRequests;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\EmployeeResponse\RespondToAbsenceEntryCommand;
use App\AbsenceRequests\Application\EmployeeResponse\RespondToAbsenceEntryHandler;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\DoctrineAbsenceRequestsExportProvider;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use Symfony\Component\Uid\Uuid;

final class Phase30BLeadAbsencesAndCalendarWorkflowTest extends DatabaseWebTestCase
{
    private const string PASSWORD = 'Phase30BPassword2027!';

    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testDirectAbsenceUnlinkedLinkedConfirmDisputeEesEncryptionAndAnnualCalendar(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-05 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $carrier = $this->createCarrier('Traeger 30B');
        $facility = $this->createFacility('Kita Phase 30B', planningYear: 2027, carrierId: $carrier->getId());
        $otherFacility = $this->createFacility('Kita Zweitstandort 30B', planningYear: 2027, carrierId: $carrier->getId());

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaMitte = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Mitte'));
        $areaSued = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Sued'));

        $unlinkedStaffId = StaffId::fromString('01950000-0000-7000-8000-00000030b001');
        $linkedEmp1Id = StaffId::fromString('01950000-0000-7000-8000-00000030b002');
        $linkedEmp2Id = StaffId::fromString('01950000-0000-7000-8000-00000030b003');
        $suedStaffId = StaffId::fromString('01950000-0000-7000-8000-00000030b004');
        $homeLeadStaffId = StaffId::fromString('01950000-0000-7000-8000-00000030b005');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaMitte->getId(), $facility->getId(), 'Mitte', 0),
                new FacilityAreaSummary($areaSued->getId(), $facility->getId(), 'Sued', 1),
            ],
            staffMembers: [
                new StaffMemberRecord($unlinkedStaffId, 'Ute OhneKonto', 'P-301', $areaMitte->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
                new StaffMemberRecord($linkedEmp1Id, 'Lina KontoEins', 'P-302', $areaMitte->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 1, true),
                new StaffMemberRecord($linkedEmp2Id, 'Lukas KontoZwei', 'P-303', $areaMitte->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 2, true),
                new StaffMemberRecord($suedStaffId, 'Sven SuedGruppe', 'P-304', $areaSued->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 3, true),
                new StaffMemberRecord($homeLeadStaffId, 'Hanna StammLeitung', 'P-305', $areaSued->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 4, true),
            ],
            weeks: [],
        ));

        $leitung = $this->createUser('leitung-30b@example.test', 'Leitung 30B', self::PASSWORD, UserRole::Leitung, facilityId: $facility->getId());
        $emp1 = $this->createUser('emp1-30b@example.test', 'Lina KontoEins', self::PASSWORD, UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $linkedEmp1Id);
        $emp2 = $this->createUser('emp2-30b@example.test', 'Lukas KontoZwei', self::PASSWORD, UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $linkedEmp2Id);

        // Cross-facility ROLE_LEITUNG managing otherFacility, but personally linked to $homeLeadStaffId in $facility!
        $crossFacilityLead = $this->createUser(
            email: 'cross-lead-30b@example.test',
            displayName: 'Hanna StammLeitung',
            plainPassword: self::PASSWORD,
            role: UserRole::Leitung,
            facilityId: $otherFacility->getId(),
            linkedStaffId: $homeLeadStaffId,
            carrierId: $carrier->getId(),
        );

        // Pre-seed signed January 2027 EES timesheet for $linkedEmp1Id to verify post-signature audit invalidation!
        /** @var TimesheetSignatureRepositoryInterface $sigRepo */
        $sigRepo = static::getContainer()->get(TimesheetSignatureRepositoryInterface::class);
        $sigRepo->save(new TimesheetSignatureEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $linkedEmp1Id,
            year: 2027,
            month: 1,
            signerUserId: $emp1->getId(),
            signerNameSnapshot: 'Lina KontoEins',
            signedAtUtc: new \DateTimeImmutable('2027-01-04 16:00:00', new \DateTimeZone('UTC')),
            signedTimezone: 'Europe/Berlin',
            snapshotVersion: 'v1',
            snapshotHashSha256: hash('sha256', 'initial-jan-2027'),
            snapshotPayloadJson: '{}',
            confirmationText: 'Bestaetigt',
            signatureMode: TimesheetSignatureMode::TypedName,
            signatureTypedName: 'Lina KontoEins',
        ));

        // 1. Leitung configures Jan 2027 quota rule: max 2/area, max 4/facility
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=quotas');
        self::assertResponseIsSuccessful();
        $quotaToken = $crawler->filter('form[action$="/quotas/save"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/quotas/save', [
            '_token' => $quotaToken,
            'name' => 'Januar-Limit',
            'start_date' => '2027-01-01',
            'end_date' => '2027-01-31',
            'max_per_area' => '2',
            'max_per_facility' => '4',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();

        // 2. Approvals tab shows direct-record form with "(ohne Konto)" marker ONLY for unlinked staff
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=approvals');
        self::assertResponseIsSuccessful();
        $selectText = $crawler->filter('#direct-staff-id')->text();
        self::assertStringContainsString('Ute OhneKonto (Mitte) (ohne Konto)', $selectText);
        self::assertStringContainsString('Lina KontoEins (Mitte)', $selectText);
        self::assertStringNotContainsString('Lina KontoEins (Mitte) (ohne Konto)', $selectText);

        $directToken = $crawler->filter('form[action$="/direct-record"] input[name="_token"]')->attr('value');

        // 3. Lead records Urlaub for unlinked staff (2027-01-12) -> immediately final (not_required)
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/direct-record', [
            '_token' => $directToken,
            'staff_id' => $unlinkedStaffId->toString(),
            'type' => AbsenceRequestType::Urlaub->value,
            'start_date' => '2027-01-12',
            'end_date' => '2027-01-12',
            'note' => 'Urlaubsliste Papier',
        ]);
        self::assertResponseRedirects();

        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $unlinkedReqs = $absRepo->findByFacilityAndStaff($facility->getId(), $unlinkedStaffId);
        self::assertCount(1, $unlinkedReqs);
        self::assertTrue($unlinkedReqs[0]->isRecordedByManagement());
        self::assertSame(AbsenceRequestStatus::Approved, $unlinkedReqs[0]->getStatus());
        self::assertSame(AbsenceEmployeeConfirmationStatus::NotRequired, $unlinkedReqs[0]->getEmployeeConfirmationStatus());

        // Immediately visible in schedule (KW 2 of 2027, Tue = day 2)
        $snapAfterUnlinked = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snapAfterUnlinked);
        $foundUnlinkedNote = null;
        foreach ($snapAfterUnlinked->weeks as $wk) {
            if ($wk->weekNumber === 2) {
                foreach ($wk->employeeRows as $row) {
                    if ($row->staffId->equals($unlinkedStaffId)) {
                        $foundUnlinkedNote = $row->days[2]->dayNote ?? null;
                    }
                }
            }
        }
        self::assertSame('Urlaub', $foundUnlinkedNote);

        // 4. Lead records Urlaub for linked staff emp1 (2027-01-12) -> pending Four-Eyes confirmation + EES audit + notification
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/direct-record', [
            '_token' => $directToken,
            'staff_id' => $linkedEmp1Id->toString(),
            'type' => AbsenceRequestType::Urlaub->value,
            'start_date' => '2027-01-12',
            'end_date' => '2027-01-12',
            'note' => 'Abgestimmt im Teamgespraech',
        ]);
        self::assertResponseRedirects();

        $emp1Reqs = $absRepo->findByFacilityAndStaff($facility->getId(), $linkedEmp1Id);
        self::assertCount(1, $emp1Reqs);
        $emp1ReqId = $emp1Reqs[0]->getId();
        self::assertTrue($emp1Reqs[0]->isRecordedByManagement());
        self::assertSame(AbsenceEmployeeConfirmationStatus::Pending, $emp1Reqs[0]->getEmployeeConfirmationStatus());

        // Verify EES post-signature audit event was emitted!
        $this->entityManager->clear();
        $eesAuditCount = (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM security_audit_logs WHERE action = 'timesheet.modified_after_signature' AND target_type = 'timesheet_signature'",
        );
        self::assertGreaterThanOrEqual(1, $eesAuditCount);

        // Verify notification dispatched to emp1
        /** @var list<NotificationEntity> $emp1Notifs */
        $emp1Notifs = $this->entityManager->getRepository(NotificationEntity::class)->findBy([
            'recipientUserId' => $emp1->getIdString(),
            'type' => NotificationType::AbsenceRecordedConfirmationRequired,
        ]);
        self::assertCount(1, $emp1Notifs);

        // 5. Quota limit in Mitte is now 2/2 on 2027-01-12!
        // Recording a 3rd absence in Mitte WITHOUT confirm_quota_override must be rejected with quota warning flash!
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/direct-record', [
            '_token' => $directToken,
            'staff_id' => $linkedEmp2Id->toString(),
            'type' => AbsenceRequestType::Azv->value,
            'start_date' => '2027-01-12',
            'end_date' => '2027-01-12',
        ]);
        self::assertResponseRedirects();
        $this->entityManager->clear();
        self::assertSame(0, count($absRepo->findByFacilityAndStaff($facility->getId(), $linkedEmp2Id)));

        // Recording WITH confirm_quota_override=1 succeeds and stores quotaExceededAtSubmission=true
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/direct-record', [
            '_token' => $directToken,
            'staff_id' => $linkedEmp2Id->toString(),
            'type' => AbsenceRequestType::Azv->value,
            'start_date' => '2027-01-12',
            'end_date' => '2027-01-12',
            'confirm_quota_override' => '1',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var AbsenceRequestRepositoryInterface $freshAbsRepo */
        $freshAbsRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $emp2Reqs = $freshAbsRepo->findByFacilityAndStaff($facility->getId(), $linkedEmp2Id);
        self::assertCount(1, $emp2Reqs);
        $emp2ReqId = $emp2Reqs[0]->getId();
        self::assertTrue($emp2Reqs[0]->isQuotaExceededAtSubmission());
        self::assertSame(AbsenceEmployeeConfirmationStatus::Pending, $emp2Reqs[0]->getEmployeeConfirmationStatus());

        // Also record RT for cross-facility PersonalHomeFacility lead ($homeLeadStaffId) on 2027-01-14
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/direct-record', [
            '_token' => $directToken,
            'staff_id' => $homeLeadStaffId->toString(),
            'type' => AbsenceRequestType::Regenerationstag->value,
            'start_date' => '2027-01-14',
            'end_date' => '2027-01-14',
        ]);
        self::assertResponseRedirects();
        $homeLeadReqs = $absRepo->findByFacilityAndStaff($facility->getId(), $homeLeadStaffId);
        self::assertCount(1, $homeLeadReqs);
        $homeLeadReqId = $homeLeadReqs[0]->getId();
        self::assertSame(AbsenceEmployeeConfirmationStatus::Pending, $homeLeadReqs[0]->getEmployeeConfirmationStatus());

        // 6. Employee 1 sees confirmation card + dashboard banner, then confirms!
        $this->loginUserWithMfa($emp1);
        $dashCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $dashCrawler->filter('[data-pending-absence-confirmations-banner]')->count());

        $emp1Crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $emp1Crawler->filter('#ar-confirm-card')->count());
        self::assertStringContainsString('Bestaetigung ausstehend', $emp1Crawler->filter('#ar-confirm-card')->text());

        $emp1ConfirmToken = $emp1Crawler->filter(sprintf('form[action$="/requests/%s/confirm-response"] input[name="_token"]', $emp1ReqId))->attr('value');

        // Colleague emp1 trying to confirm emp2's entry is strictly denied (Four-Eyes -> AccessDenied / 403)!
        /** @var RespondToAbsenceEntryHandler $respondHandler */
        $respondHandler = static::getContainer()->get(RespondToAbsenceEntryHandler::class);
        try {
            $respondHandler->handle(new RespondToAbsenceEntryCommand(
                facilityId: $facility->getId(),
                requestId: $emp2ReqId,
                decision: RespondToAbsenceEntryCommand::DECISION_CONFIRM,
                note: null,
                actor: $emp1,
            ));
            self::fail('Expected colleague emp1 to be denied confirming emp2 direct absence.');
        } catch (AbsenceRequestsAccessDeniedException) {
            self::addToAssertionCount(1);
        }

        // Confirm own entry
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$emp1ReqId.'/confirm-response', [
            '_token' => $emp1ConfirmToken,
            'decision' => 'confirm',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $emp1Reloaded = $absRepo->findById($emp1ReqId);
        self::assertNotNull($emp1Reloaded);
        self::assertSame(AbsenceEmployeeConfirmationStatus::Confirmed, $emp1Reloaded->getEmployeeConfirmationStatus());
        self::assertNotNull($emp1Reloaded->getEmployeeConfirmedAt());

        // ROLE_MITARBEITER cannot access ?tab=calendar or /requests/calendar/day -> 403!
        self::assertSame(0, $emp1Crawler->filter('a[href*="tab=calendar"]')->count());
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-01-12');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // 7. Employee 2 disputes their entry with encrypted note -> stored as ciphertext in DB, lead notified!
        $this->loginUserWithMfa($emp2);
        $emp2Crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $emp2DisputeToken = $emp2Crawler->filter(sprintf('button[data-dispute-absence-trigger][data-dispute-action$="/requests/%s/confirm-response"]', $emp2ReqId))->attr('data-dispute-token');

        $disputePlaintext = 'Ich hatte fuer den 12.01. eigentlich Urlaub statt AZV besprochen.';
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$emp2ReqId.'/confirm-response', [
            '_token' => $emp2DisputeToken,
            'decision' => 'dispute',
            'note' => $disputePlaintext,
        ]);
        self::assertResponseRedirects();

        // Check raw DB ciphertext (#[EncryptedField]) and decrypted entity value
        $rawNote = $this->entityManager->getConnection()->fetchOne(
            'SELECT employee_confirmation_note FROM absence_requests WHERE id = :id',
            ['id' => $emp2ReqId],
        );
        self::assertIsString($rawNote);
        self::assertNotSame($disputePlaintext, $rawNote);
        self::assertStringNotContainsString('Urlaub statt AZV', $rawNote);

        $this->entityManager->clear();
        $emp2Reloaded = $absRepo->findById($emp2ReqId);
        self::assertNotNull($emp2Reloaded);
        self::assertSame(AbsenceEmployeeConfirmationStatus::Disputed, $emp2Reloaded->getEmployeeConfirmationStatus());
        self::assertSame($disputePlaintext, $emp2Reloaded->getEmployeeConfirmationNote());

        // Verify lead received AbsenceRecordedDisputed notification
        /** @var list<NotificationEntity> $disputeNotifs */
        $disputeNotifs = $this->entityManager->getRepository(NotificationEntity::class)->findBy([
            'recipientUserId' => $leitung->getIdString(),
            'type' => NotificationType::AbsenceRecordedDisputed,
        ]);
        self::assertCount(1, $disputeNotifs);

        // 8. Cross-facility PersonalHomeFacility lead confirms own entry without 403!
        $this->loginUserWithMfa($crossFacilityLead);
        $crossCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $crossToken = $crossCrawler->filter(sprintf('form[action$="/requests/%s/confirm-response"] input[name="_token"]', $homeLeadReqId))->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$homeLeadReqId.'/confirm-response', [
            '_token' => $crossToken,
            'decision' => 'confirm',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $homeLeadReloaded = $absRepo->findById($homeLeadReqId);
        self::assertNotNull($homeLeadReloaded);
        self::assertSame(AbsenceEmployeeConfirmationStatus::Confirmed, $homeLeadReloaded->getEmployeeConfirmationStatus());

        // 9. Leitung views ?tab=calendar&year=2027 (all 12 months, Limit erreicht on 2027-01-12) and Day JSON
        $this->loginUserWithMfa($leitung);
        $calCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027');
        self::assertResponseIsSuccessful();
        self::assertSame(12, $calCrawler->filter('.mgmt-cal-month-card')->count());
        $jan12Btn = $calCrawler->filter('button[data-annual-cal-day="2027-01-12"]');
        self::assertSame(1, $jan12Btn->count());
        self::assertSame('reached', $jan12Btn->attr('data-annual-cal-status'));
        self::assertStringContainsString('Limit erreicht', $jan12Btn->text());

        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-01-12');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $dayPayload */
        $dayPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2027-01-12', $dayPayload['dateIso']);
        self::assertSame('reached', $dayPayload['status']);
        self::assertSame(3, $dayPayload['approvedCount']);

        // Also verify DSGVO export includes the 4 new fields
        /** @var DoctrineAbsenceRequestsExportProvider $exportProvider */
        $exportProvider = static::getContainer()->get(DoctrineAbsenceRequestsExportProvider::class);
        $exported = $exportProvider->exportForFacility($facility->getId(), $linkedEmp2Id);
        self::assertCount(1, $exported['absence_requests']);
        self::assertTrue($exported['absence_requests'][0]['recorded_by_management']);
        self::assertSame('disputed', $exported['absence_requests'][0]['employee_confirmation_status']);
        self::assertSame($disputePlaintext, $exported['absence_requests'][0]['employee_confirmation_note']);
    }

    public function testAreaRestrictedPlanerWithoutSensitivePermissionIsStrictlyScopedAndHealthMasked(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-05 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Planer Scope 30B', planningYear: 2027);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaMitte = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Mitte'));
        $areaSued = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Sued'));

        $mitteStaffId = StaffId::fromString('01950000-0000-7000-8000-00000030b101');
        $suedStaffId = StaffId::fromString('01950000-0000-7000-8000-00000030b102');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaMitte->getId(), $facility->getId(), 'Mitte', 0),
                new FacilityAreaSummary($areaSued->getId(), $facility->getId(), 'Sued', 1),
            ],
            staffMembers: [
                new StaffMemberRecord($mitteStaffId, 'Mira Mitte', 'P-401', $areaMitte->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
                new StaffMemberRecord($suedStaffId, 'Stefan Sued', 'P-402', $areaSued->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 1, true),
            ],
            weeks: [],
        ));

        // Default ROLE_PLANER restricted to area Mitte (has ScheduleEdit, lacks AbsenceRequestManage & ScheduleViewSensitive)
        $planer = $this->createUser(
            email: 'planer-mitte-30b@example.test',
            displayName: 'Planer Mitte',
            plainPassword: self::PASSWORD,
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaMitte->getId()],
        );

        // Seed a sick leave for Mira Mitte AND an approved Urlaub for Stefan Sued on 2027-01-13
        $nowUtc = new \DateTimeImmutable('2027-01-05 08:00:00', new \DateTimeZone('UTC'));
        $this->entityManager->persist(new SickLeaveRecordEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $mitteStaffId,
            sickLeaveType: SickLeaveType::KrankMitAttest,
            startDate: new \DateTimeImmutable('2027-01-13'),
            endDate: new \DateTimeImmutable('2027-01-13'),
            recordedByUserId: $planer->getId(),
            note: null,
            createdAt: $nowUtc,
        ));
        $suedAbsence = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $suedStaffId,
            requestedByUserId: $planer->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2027-01-13'),
            endDate: new \DateTimeImmutable('2027-01-13'),
            createdAt: $nowUtc,
        );
        $suedAbsence->markRecordedByManagement($planer->getId(), 'Leitung', $nowUtc, AbsenceEmployeeConfirmationStatus::NotRequired);
        $this->entityManager->persist($suedAbsence);
        $this->entityManager->flush();

        $this->loginUserWithMfa($planer);

        // 1. ROLE_PLANER cannot POST direct-record -> 403
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/direct-record', [
            '_token' => 'ignored-before-permission-check',
            'staff_id' => $suedStaffId->toString(),
            'type' => AbsenceRequestType::Urlaub->value,
            'start_date' => '2027-01-14',
            'end_date' => '2027-01-14',
        ]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // 2. Annual calendar forbids requesting forbidden area Sued -> 403
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027&areaId='.$areaSued->getIdString());
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-01-13&areaId='.$areaSued->getIdString());
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // 3. Annual calendar & day JSON strictly isolate to Mitte (never show Stefan Sued) AND mask sick leave (Art. 9 DSGVO)
        $calCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=calendar&year=2027');
        self::assertResponseIsSuccessful();
        $areaFilterText = $calCrawler->filter('#mgmt-cal-area-filter')->text();
        self::assertStringContainsString('Mitte', $areaFilterText);
        self::assertStringNotContainsString('Sued', $areaFilterText);

        $jan13Btn = $calCrawler->filter('button[data-annual-cal-day="2027-01-13"]');
        self::assertStringNotContainsString('Krank', (string) $jan13Btn->attr('title'));
        self::assertStringNotContainsString('Krank', $jan13Btn->text());
        self::assertStringNotContainsString('KA', $jan13Btn->text());

        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests/calendar/day?date=2027-01-13');
        self::assertResponseIsSuccessful();
        $rawJson = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Stefan Sued', $rawJson);
        self::assertStringNotContainsString('Krank', $rawJson);
        self::assertStringNotContainsString('Attest', $rawJson);
        /** @var array{canViewSensitive: bool, sickCount: int, approvedCount: int, entries: list<array{staffDisplayName: string, typeLabel: string, isSick: bool, category: string}>} $payload */
        $payload = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($payload['canViewSensitive']);
        self::assertSame(0, $payload['sickCount']);
        self::assertSame(1, $payload['approvedCount']);
        self::assertCount(1, $payload['entries']);
        self::assertSame('Mira Mitte', $payload['entries'][0]['staffDisplayName']);
        self::assertSame('Abwesend', $payload['entries'][0]['typeLabel']);
        self::assertFalse($payload['entries'][0]['isSick']);
        self::assertSame('absent_neutral', $payload['entries'][0]['category']);
    }
}
