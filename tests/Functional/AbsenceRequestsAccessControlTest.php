<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\RecordSickLeave\RecordSickLeaveRangeCommand;
use App\AbsenceRequests\Application\RecordSickLeave\RecordSickLeaveRangeHandler;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class AbsenceRequestsAccessControlTest extends DatabaseWebTestCase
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

    public function testEmployeePrivacyOwnActions403GuardsAndServerSideSickBadgeMasking(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-07-05 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facilityA = $this->createFacility('Kita Alpha', planningYear: 2027, storageMode: FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Kita Beta', planningYear: 2027, storageMode: FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createAreaHandler */
        $createAreaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createAreaHandler->handle(new CreateAreaCommand($facilityA->getId(), 'Gruppe A'));

        $staff1Id = StaffId::fromString('01950000-0000-7000-8000-000000000801');
        $staff2Id = StaffId::fromString('01950000-0000-7000-8000-000000000802');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityA->getId(),
            planningYear: 2027,
            facilityName: $facilityA->getName(),
            facilityType: $facilityA->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaA->getId(), $facilityA->getId(), $areaA->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord($staff1Id, 'Eigene Kraft', 'P-11', $areaA->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
                new StaffMemberRecord($staff2Id, 'Geheime Kollegin', 'P-12', $areaA->getId(), false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 1, true),
            ],
            weeks: [
                (new WeekScheduleRecord(weekNumber: 28))->markPublished(
                    new \DateTimeImmutable('2027-07-01 08:00:00', new \DateTimeZone('UTC')),
                ),
            ],
        ));

        $leitungA = $this->createUser(
            email: 'leitung-a@example.test',
            displayName: 'Leitung Alpha',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $employeeA = $this->createUser(
            email: 'ma-a@example.test',
            displayName: 'Eigene Kraft',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staff1Id,
        );
        $leitungB = $this->createUser(
            email: 'leitung-b@example.test',
            displayName: 'Leitung Beta',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facilityB->getId(),
        );

        // Seed quota rule and a sick leave for "Geheime Kollegin" (staff2) in KW 28 (2027-07-12..2027-07-16)
        /** @var AbsenceQuotaRuleRepositoryInterface $quotaRepo */
        $quotaRepo = static::getContainer()->get(AbsenceQuotaRuleRepositoryInterface::class);
        $rule = new AbsenceQuotaRuleEntity(
            id: '01950000-0000-7000-8000-000000000901',
            facilityId: $facilityA->getId(),
            name: 'Standard',
            startDate: null,
            endDate: null,
            maxPerArea: 2,
            maxPerFacility: 4,
        );
        $quotaRepo->save($rule);

        /** @var RecordSickLeaveRangeHandler $sickHandler */
        $sickHandler = static::getContainer()->get(RecordSickLeaveRangeHandler::class);
        $sickHandler->handle(new RecordSickLeaveRangeCommand(
            facilityId: $facilityA->getId(),
            staffId: $staff2Id,
            sickLeaveType: SickLeaveType::KrankMitAttest,
            startDateIso: '2027-07-12',
            endDateIso: '2027-07-15',
            note: 'Vertrauliche Diagnose-Notiz',
            actor: $leitungA,
        ));

        // 1. ROLE_MITARBEITER views hub: privacy-safe capacity calendar has ZERO other staff names or sick codes
        $this->loginUserWithMfa($employeeA);
        $crawler = $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $hubHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Freie Kapazitaeten', $hubHtml);
        self::assertStringNotContainsString('Geheime Kollegin', $hubHtml);
        self::assertStringNotContainsString('Krank mit Attest', $hubHtml);
        self::assertStringNotContainsString('Vertrauliche Diagnose-Notiz', $hubHtml);

        // 2. ROLE_MITARBEITER submits and cancels own pending request
        $submitToken = $crawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/submit', [
            '_token' => $submitToken,
            'type' => AbsenceRequestType::Azv->value,
            'start_date' => '2027-07-20',
            'end_date' => '2027-07-20',
        ]);
        self::assertResponseRedirects();

        /** @var AbsenceRequestRepositoryInterface $absenceRepo */
        $absenceRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $ownReqs = $absenceRepo->findByFacilityAndStaff($facilityA->getId(), $staff1Id);
        self::assertCount(1, $ownReqs);
        $reqId = $ownReqs[0]->getId();

        $crawler = $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $cancelToken = $crawler->filter(sprintf('form[action$="/requests/%s/cancel"] input[name="_token"]', $reqId))->attr('value');
        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/'.$reqId.'/cancel', [
            '_token' => $cancelToken,
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $cancelled = $absenceRepo->findById($reqId);
        self::assertNotNull($cancelled);
        self::assertSame(AbsenceRequestStatus::Cancelled, $cancelled->getStatus());

        // 3. ROLE_MITARBEITER gets 403 on approve/reject, quota management, and sick-leave wizard
        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/'.$reqId.'/decide', [
            '_token' => 'dummy',
            'decision' => 'approve',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/quotas/save', [
            '_token' => 'dummy',
            'name' => 'Hack',
            'max_per_area' => '9',
            'max_per_facility' => '9',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/quotas/'.$rule->getId().'/delete', [
            '_token' => 'dummy',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/sick-leave', [
            '_token' => 'dummy',
            'staff_id' => $staff2Id->toString(),
            'sick_leave_type' => SickLeaveType::Krank->value,
            'start_date' => '2027-07-12',
            'end_date' => '2027-07-13',
        ]);
        self::assertResponseStatusCodeSame(403);

        // 4. On /schedule/2027/28, ROLE_MITARBEITER sees other employee's sick badge masked server-side to "Abwesend" (NO "Attest", NO "Krank", NO "15.07.")
        $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/schedule/2027/28');
        self::assertResponseIsSuccessful();
        $scheduleHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-absence-badge="masked"', $scheduleHtml);
        self::assertStringContainsString('Abwesend', $scheduleHtml);
        self::assertStringNotContainsString('Attest bis 15.07.', $scheduleHtml);
        self::assertStringNotContainsString('Krank mit Attest', $scheduleHtml);

        // 5. Cross-tenant isolation: Facility B Leitung gets 403 on ALL Facility A /requests/* routes
        $this->loginUserWithMfa($leitungB);

        $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/requests');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/'.$reqId.'/decide', [
            '_token' => 'dummy',
            'decision' => 'approve',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/quotas/save', [
            '_token' => 'dummy',
            'name' => 'CrossTenant',
            'max_per_area' => '1',
            'max_per_facility' => '1',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/requests/sick-leave', [
            '_token' => 'dummy',
            'staff_id' => $staff1Id->toString(),
            'sick_leave_type' => SickLeaveType::Krank->value,
            'start_date' => '2027-07-12',
            'end_date' => '2027-07-12',
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testDualStorageGuardrailAllowsSickLeaveWizardInFileZipModeWhileBlockingDbWorkflows(): void
    {
        $this->client->disableReboot();

        $zipFacility = $this->createFacility(
            name: 'Kita ZIP 7A',
            planningYear: 2027,
            storageMode: FacilityStorageMode::FileZip,
        );

        $staff1Id = StaffId::fromString('01950000-0000-7000-8000-000000000899');

        $leitungZip = $this->createUser(
            email: 'leitung-zip-7a@example.test',
            displayName: 'Leitung ZIP',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $zipFacility->getId(),
        );
        $this->loginUserWithMfa($leitungZip);

        // Hit hub first so session is initialized in FileZip mode
        $this->client->request('GET', '/facilities/'.$zipFacility->getIdString().'/requests?tab=approvals');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Datenbank-Modus erforderlich', (string) $this->client->getResponse()->getContent());

        // Upload a FileZip workspace archive via HTTP so the session workspace is populated cleanly
        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        $zipBinary = $codec->encode(new WorkspaceSnapshot(
            facilityId: $zipFacility->getId(),
            planningYear: 2027,
            facilityName: $zipFacility->getName(),
            facilityType: $zipFacility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord($staff1Id, 'Testkraft ZIP', 'Z-1', null, false, 5, 39.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
            ],
            weeks: [
                (new WeekScheduleRecord(weekNumber: 28))->markPublished(
                    new \DateTimeImmutable('2027-07-01 08:00:00', new \DateTimeZone('UTC')),
                ),
            ],
        ));
        $tmpZipPath = tempnam(sys_get_temp_dir(), 'zip7a_');
        self::assertIsString($tmpZipPath);
        file_put_contents($tmpZipPath, $zipBinary);

        try {
            $wsCrawler = $this->client->request('GET', '/facilities/'.$zipFacility->getIdString().'/workspace');
            self::assertResponseIsSuccessful();
            $uploadToken = $wsCrawler->filter('form[action$="/workspace/upload"] input[name="_token"]')->attr('value');

            $uploadedFile = new UploadedFile($tmpZipPath, 'workspace.zip', 'application/zip', null, true);
            $this->client->request('POST', '/facilities/'.$zipFacility->getIdString().'/workspace/upload', [
                '_token' => $uploadToken,
            ], [
                'workspace_archive' => $uploadedFile,
            ]);
            self::assertResponseRedirects();
        } finally {
            @unlink($tmpZipPath);
        }

        // Use Sick-Leave Range Wizard directly in FileZip mode
        $crawler = $this->client->request('GET', '/facilities/'.$zipFacility->getIdString().'/requests?tab=sick_leave');
        self::assertResponseIsSuccessful();
        $sickToken = $crawler->filter('form[action$="/requests/sick-leave"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$zipFacility->getIdString().'/requests/sick-leave', [
            '_token' => $sickToken,
            'staff_id' => $staff1Id->toString(),
            'sick_leave_type' => SickLeaveType::Kindkrank->value,
            'start_date' => '2027-07-12',
            'end_date' => '2027-07-13',
        ]);
        self::assertResponseRedirects();

        // Verify schedule KW 28 in FileZip session contains Kindkrank on Mon & Tue
        $this->client->request('GET', '/facilities/'.$zipFacility->getIdString().'/schedule/2027/28');
        self::assertResponseIsSuccessful();
        $scheduleHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Kindkrank', $scheduleHtml);
    }
}
