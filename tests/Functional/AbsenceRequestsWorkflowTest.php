<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;

final class AbsenceRequestsWorkflowTest extends DatabaseWebTestCase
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

    public function testEndToEndQuotaVacationAutoApprovalSickWizardAndTimeCorrectionWorkflows(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-07-05 09:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility(
            name: 'Kita Sonnenblume 7A',
            planningYear: 2027,
            storageMode: FacilityStorageMode::Database,
        );

        /** @var CreateAreaHandler $createAreaHandler */
        $createAreaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area1 = $createAreaHandler->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Eins'));

        $staff1Id = StaffId::fromString('01950000-0000-7000-8000-000000000701');
        $staff2Id = StaffId::fromString('01950000-0000-7000-8000-000000000702');
        $staff3Id = StaffId::fromString('01950000-0000-7000-8000-000000000703');

        // Seed workspace with KW 28 (2027-07-12..2027-07-16) and KW 29 (2027-07-19..2027-07-23)
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($area1->getId(), $facility->getId(), $area1->getName(), 0),
            ],
            staffMembers: [
                new StaffMemberRecord($staff1Id, 'Testkraft Eins', 'P-01', $area1->getId(), false, 5, 39.0, 30.0, 0.0, 600, 2.0, 2.0, 0, true),
                new StaffMemberRecord($staff2Id, 'Testkraft Zwei', 'P-02', $area1->getId(), false, 5, 39.0, 30.0, 0.0, 480, 2.0, 2.0, 1, true),
                new StaffMemberRecord($staff3Id, 'Testkraft Drei', 'P-03', $area1->getId(), false, 5, 39.0, 30.0, 0.0, 120, 2.0, 2.0, 2, true),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 29, // 2027-07-19 (Mo) .. 2027-07-23 (Fr)
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staff1Id,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-7a@example.test',
            displayName: 'Leitung 7A',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $emp1 = $this->createUser(
            email: 'ma1-7a@example.test',
            displayName: 'Testkraft Eins',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff1Id,
        );
        $emp2 = $this->createUser(
            email: 'ma2-7a@example.test',
            displayName: 'Testkraft Zwei',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff2Id,
        );

        // 1. Leitung configures default quota (max 2/area, max 4/house) AND Ferien quota (max 1/area, max 3/house)
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=quotas');
        self::assertResponseIsSuccessful();
        $quotaToken = $crawler->filter('form[action$="/quotas/save"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/quotas/save', [
            '_token' => $quotaToken,
            'name' => 'Standard',
            'start_date' => '',
            'end_date' => '',
            'max_per_area' => '2',
            'max_per_facility' => '4',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/quotas/save', [
            '_token' => $quotaToken,
            'name' => 'Sommerferien',
            'start_date' => '2027-07-12',
            'end_date' => '2027-07-18',
            'max_per_area' => '1',
            'max_per_facility' => '3',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects();

        // 2. Employee 1 submits vacation in Ferien (KW 28: Mon 2027-07-12 .. Wed 2027-07-14)
        $this->loginUserWithMfa($emp1);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $submitToken = $crawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/submit', [
            '_token' => $submitToken,
            'type' => AbsenceRequestType::Urlaub->value,
            'start_date' => '2027-07-12',
            'end_date' => '2027-07-14',
            'employee_note' => 'Familienurlaub',
        ]);
        self::assertResponseRedirects();

        /** @var AbsenceRequestRepositoryInterface $absenceRepo */
        $absenceRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $emp1Requests = $absenceRepo->findByFacilityAndStaff($facility->getId(), $staff1Id);
        self::assertCount(1, $emp1Requests);
        $emp1ReqId = $emp1Requests[0]->getId();
        self::assertFalse($emp1Requests[0]->isQuotaExceededAtSubmission());
        self::assertSame(AbsenceRequestStatus::Pending, $emp1Requests[0]->getStatus());

        // 3. Leitung approves Employee 1's vacation with 1 click
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=approvals');
        self::assertResponseIsSuccessful();
        $decideToken1 = $crawler->filter(sprintf('form[action$="/requests/%s/decide"] input[name="_token"]', $emp1ReqId))->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$emp1ReqId.'/decide', [
            '_token' => $decideToken1,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects();

        // Verify schedule KW 28 contains "Urlaub" AND weekly schedule HTML renders the approved vacation badge
        $snapshotAfterApprove = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snapshotAfterApprove);
        $week28 = null;
        foreach ($snapshotAfterApprove->weeks as $w) {
            if ($w->weekNumber === 28) {
                $week28 = $w;
            }
        }
        self::assertNotNull($week28);
        $emp1WeekRow = null;
        foreach ($week28->employeeRows as $r) {
            if ($r->staffId->equals($staff1Id)) {
                $emp1WeekRow = $r;
            }
        }
        self::assertNotNull($emp1WeekRow);
        self::assertSame('Urlaub', $emp1WeekRow->days[1]->dayNote);
        self::assertSame('Urlaub', $emp1WeekRow->days[2]->dayNote);
        self::assertSame('Urlaub', $emp1WeekRow->days[3]->dayNote);

        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/schedule/2027/28');
        self::assertResponseIsSuccessful();
        $scheduleHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Genehmigt: Urlaub (12.07.-14.07.)', $scheduleHtml);

        // Verify AutoScheduleSolver respects Employee 1's approved vacation and does NOT schedule Employee 1 on Mon-Wed!
        $solver = new AutoScheduleSolver();
        $draft = $solver->solve(new AutoScheduleRequest(
            snapshot: $snapshotAfterApprove,
            fromWeek: 28,
            toWeek: 28,
        ));
        $draftWeek28 = $draft->weeks[0]->schedule;
        $draftRow1 = null;
        foreach ($draftWeek28->employeeRows as $r) {
            if ($r->staffId->equals($staff1Id)) {
                $draftRow1 = $r;
            }
        }
        self::assertNotNull($draftRow1);
        self::assertNull($draftRow1->days[1]->block1);
        self::assertSame('Urlaub', $draftRow1->days[1]->dayNote);
        self::assertNull($draftRow1->days[2]->block1);
        self::assertSame('Urlaub', $draftRow1->days[2]->dayNote);
        self::assertNull($draftRow1->days[3]->block1);
        self::assertSame('Urlaub', $draftRow1->days[3]->dayNote);

        // 4. Employee 2 submits overlapping vacation in same area during Ferien -> allowed, flagged over quota -> Leitung sees warning badge & rejects with reason
        $this->loginUserWithMfa($emp2);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $submitToken2 = $crawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/submit', [
            '_token' => $submitToken2,
            'type' => AbsenceRequestType::Urlaub->value,
            'start_date' => '2027-07-13',
            'end_date' => '2027-07-14',
        ]);
        self::assertResponseRedirects();

        $emp2Requests = $absenceRepo->findByFacilityAndStaff($facility->getId(), $staff2Id);
        self::assertCount(1, $emp2Requests);
        $emp2Req = $emp2Requests[0];
        self::assertTrue($emp2Req->isQuotaExceededAtSubmission());
        self::assertNotNull($emp2Req->getQuotaWarningSummary());
        self::assertStringContainsString('Sommerferien-Kontingent ueberschritten', $emp2Req->getQuotaWarningSummary());

        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=approvals');
        self::assertResponseIsSuccessful();
        $approvalsHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Kontingent ueberschritten', $approvalsHtml);
        self::assertStringContainsString('Sommerferien-Kontingent ueberschritten', $approvalsHtml);

        $decideToken2 = $crawler->filter(sprintf('form[action$="/requests/%s/decide"] input[name="_token"]', $emp2Req->getId()))->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/'.$emp2Req->getId().'/decide', [
            '_token' => $decideToken2,
            'decision' => 'reject',
            'decision_reason' => 'Ferien-Kontingent in Gruppe Eins bereits belegt.',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $reloadedEmp2Req = $absenceRepo->findById($emp2Req->getId());
        self::assertNotNull($reloadedEmp2Req);
        self::assertSame(AbsenceRequestStatus::Rejected, $reloadedEmp2Req->getStatus());
        self::assertSame('Ferien-Kontingent in Gruppe Eins bereits belegt.', $reloadedEmp2Req->getDecisionReason());

        // 5. Enable autoApproveHourlyOvertimeReduction & timeTrackingEnabled on facility
        /** @var UpdateFacilitySettingsHandler $updateSettingsHandler */
        $updateSettingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $updateSettingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2027,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            autoApproveHourlyOvertimeReduction: true,
        ));

        // Employee 1 submits hourly overtime reduction 12:00-14:00 on Mon 2027-07-19 (KW 29, outside Ferien, quota open!)
        $clock->setNow(new \DateTimeImmutable('2027-07-05 10:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->loginUserWithMfa($emp1);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $submitTokenHourly = $crawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/submit', [
            '_token' => $submitTokenHourly,
            'type' => AbsenceRequestType::OvertimeReductionHourly->value,
            'start_date' => '2027-07-19',
            'end_date' => '2027-07-19',
            'start_time' => '12:00',
            'end_time' => '14:00',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $emp1All = $absenceRepo->findByFacilityAndStaff($facility->getId(), $staff1Id);
        self::assertCount(2, $emp1All);
        $hourlyReq = $emp1All[0];
        self::assertSame(AbsenceRequestType::OvertimeReductionHourly, $hourlyReq->getType());
        self::assertSame(AbsenceRequestStatus::Approved, $hourlyReq->getStatus());
        self::assertSame('Automatisch (Einrichtungsregel)', $hourlyReq->getDecidedByDisplayName());

        // Verify KW 29 Mon shift trimmed from 08:00-14:00 to 08:00-12:00 with note "Mehrzeit 12:00-14:00"
        $snapshotAfterHourly = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snapshotAfterHourly);
        $week29 = null;
        foreach ($snapshotAfterHourly->weeks as $w) {
            if ($w->weekNumber === 29) {
                $week29 = $w;
            }
        }
        self::assertNotNull($week29);
        $emp1Week29 = null;
        foreach ($week29->employeeRows as $r) {
            if ($r->staffId->equals($staff1Id)) {
                $emp1Week29 = $r;
            }
        }
        self::assertNotNull($emp1Week29);
        self::assertNotNull($emp1Week29->days[1]->block1);
        self::assertSame(8, $emp1Week29->days[1]->block1->startHour);
        self::assertSame(12, $emp1Week29->days[1]->block1->endHour);
        self::assertSame('Mehrzeit 12:00-14:00', $emp1Week29->days[1]->dayNote);

        // 6. Leitung uses Sick-Leave Range Wizard (KW 29 Mon-Wed 2027-07-19..2027-07-21, Krank mit Attest) for Testkraft Drei
        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=sick_leave');
        self::assertResponseIsSuccessful();
        $sickToken = $crawler->filter('form[action$="/requests/sick-leave"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/sick-leave', [
            '_token' => $sickToken,
            'staff_id' => $staff3Id->toString(),
            'sick_leave_type' => SickLeaveType::KrankMitAttest->value,
            'start_date' => '2027-07-19',
            'end_date' => '2027-07-21',
            'note' => 'AU liegt vor',
        ]);
        self::assertResponseRedirects();

        // Check manual schedule KW 29 displays "Attest bis 21.07." AND "Mehrzeitabbau (12:00-14:00)" badges
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/schedule/2027/29');
        self::assertResponseIsSuccessful();
        $schedule29Html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Attest bis 21.07.', $schedule29Html);
        self::assertStringContainsString('Mehrzeitabbau (12:00-14:00)', $schedule29Html);

        // Check AutoScheduleSolver skips Mon-Wed for sick Testkraft Drei AND preserves Testkraft Eins's hourly reduction!
        $snapshotAfterSick = $workspaceRepo->load($facility->getId(), 2027);
        self::assertNotNull($snapshotAfterSick);
        $draft29 = $solver->solve(new AutoScheduleRequest(
            snapshot: $snapshotAfterSick,
            fromWeek: 29,
            toWeek: 29,
        ));
        $draftRow3 = null;
        $draftRow1W29 = null;
        foreach ($draft29->weeks[0]->schedule->employeeRows as $r) {
            if ($r->staffId->equals($staff3Id)) {
                $draftRow3 = $r;
            }
            if ($r->staffId->equals($staff1Id)) {
                $draftRow1W29 = $r;
            }
        }
        self::assertNotNull($draftRow3);
        self::assertNull($draftRow3->days[1]->block1);
        self::assertSame('Krank mit Attest', $draftRow3->days[1]->dayNote);
        self::assertNull($draftRow3->days[2]->block1);
        self::assertSame('Krank mit Attest', $draftRow3->days[2]->dayNote);
        self::assertNull($draftRow3->days[3]->block1);
        self::assertSame('Krank mit Attest', $draftRow3->days[3]->dayNote);

        self::assertNotNull($draftRow1W29);
        self::assertSame('Mehrzeit 12:00-14:00', $draftRow1W29->days[1]->dayNote);
        self::assertNotNull($draftRow1W29->days[1]->block1);
        self::assertSame(12, $draftRow1W29->days[1]->block1->endHour);

        // 7. Employee 1 submits Work-Time Correction Request (forgotten check-out) -> Leitung approves with 1 click
        $this->loginUserWithMfa($emp1);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=requests');
        self::assertResponseIsSuccessful();
        $tcSubmitToken = $crawler->filter('form[action$="/time-correction/submit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/time-correction/submit', [
            '_token' => $tcSubmitToken,
            'work_date' => '2027-07-05',
            'proposed_start_time' => '08:00',
            'proposed_end_time' => '16:30',
            'proposed_break_minutes' => '30',
            'reason' => 'Auschecken nach Spaetdienst vergessen',
        ]);
        self::assertResponseRedirects();

        /** @var TimeCorrectionRequestRepositoryInterface $tcRepo */
        $tcRepo = static::getContainer()->get(TimeCorrectionRequestRepositoryInterface::class);
        $tcList = $tcRepo->findByFacilityAndStaff($facility->getId(), $staff1Id);
        self::assertCount(1, $tcList);
        $tcId = $tcList[0]->getId();
        self::assertSame(TimeCorrectionRequestStatus::Pending, $tcList[0]->getStatus());

        $this->loginUserWithMfa($leitung);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=approvals');
        self::assertResponseIsSuccessful();
        $tcDecideToken = $crawler->filter(sprintf('form[action$="/time-correction/%s/decide"] input[name="_token"]', $tcId))->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/time-correction/'.$tcId.'/decide', [
            '_token' => $tcDecideToken,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $reloadedTc = $tcRepo->findById($tcId);
        self::assertNotNull($reloadedTc);
        self::assertSame(TimeCorrectionRequestStatus::Approved, $reloadedTc->getStatus());

        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $record = $timeRecordRepo->findByFacilityStaffAndDate($facility->getId(), $staff1Id, new \DateTimeImmutable('2027-07-05'));
        self::assertNotNull($record);
        self::assertTrue($record->wasRetroactivelyEdited());
        self::assertSame(TimeEntryConfirmationStatus::ConfirmedByEmployee, $record->getConfirmationStatus());
        self::assertSame(480, $record->getNetMinutes()); // 8h30 - 30m break = 8h = 480m

        /** @var TimeRecordRevisionRepositoryInterface $revisionRepo */
        $revisionRepo = static::getContainer()->get(TimeRecordRevisionRepositoryInterface::class);
        $revisions = $revisionRepo->findByTimeRecordIds([$record->getId()])[$record->getId()] ?? [];
        self::assertCount(1, $revisions);
        self::assertStringContainsString('Auschecken nach Spaetdienst vergessen', $revisions[0]->getReason());
    }
}
