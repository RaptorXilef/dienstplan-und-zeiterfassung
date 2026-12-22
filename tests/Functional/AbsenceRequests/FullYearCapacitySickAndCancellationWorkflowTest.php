<?php

declare(strict_types=1);

namespace App\Tests\Functional\AbsenceRequests;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;

final class FullYearCapacitySickAndCancellationWorkflowTest extends DatabaseWebTestCase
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

    public function testTimesheetOptionAStartDateGuardAndRemarksEditClear(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('Europe/Berlin')));

        $facility = $this->createFacility('Kita Option A 16F', planningYear: 2026);
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Gruppe Nord'));

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            timeTrackingEnabledFrom: new \DateTimeImmutable('2026-12-10'),
            updateTimeTrackingEnabledFrom: true,
        ));

        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000016f01');
        $row50 = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                2 => new DayEntryRecord(2, new ShiftBlockRecord(7, 30, 16, 0)), // Tue 2026-12-08 (< start date)
                5 => new DayEntryRecord(5, new ShiftBlockRecord(7, 30, 16, 0)), // Fri 2026-12-11 (>= start date, past)
            ],
        );
        $row51 = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                2 => new DayEntryRecord(2, new ShiftBlockRecord(7, 30, 16, 0)), // Tue 2026-12-15 (today)
            ],
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $publishedAt = new \DateTimeImmutable('2026-12-01 08:00:00', new \DateTimeZone('UTC'));
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord($staffId, 'Mia Stempel', 'PN-16F1', $area->getId(), false, 5, 40.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(50, [], [$row50], $publishedAt, '01950000-0000-7000-8000-000000016f99', new PublishedWeekSnapshot([], [$row50])),
                new WeekScheduleRecord(51, [], [$row51], $publishedAt, '01950000-0000-7000-8000-000000016f99', new PublishedWeekSnapshot([], [$row51])),
            ],
        ));

        $emp = $this->createUser(
            email: 'mia-16f@example.test',
            displayName: 'Mia Stempel',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $this->loginUserWithMfa($emp);

        $tsUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staffId->toString());
        $crawler = $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();

        // Dec 8 (before start date) keeps planned shift; Dec 11 (after start date, past unpunched) shows "Nicht gestempelt" + Korrektur link
        self::assertStringContainsString('07:30-16:00', $html);
        self::assertStringContainsString('Nicht gestempelt', $html);
        self::assertStringContainsString('timesheet-row-unpunched', $html);
        self::assertStringContainsString('Korrektur beantragen', $html);
        self::assertStringNotContainsString('Korr. (bestaetigt)', $html);

        // Exactly 1 row should be marked unpunched (Dec 11; NOT Dec 8 before start date, NOT Dec 15 today!)
        self::assertSame(1, $crawler->filter('tr.timesheet-row-unpunched')->count());

        // Employee saves own remark on 2026-12-11, reloads to verify prefill + clear button, then clears it
        $remarksToken = (string) $crawler->filter('form[data-timesheet-remarks-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $tsUrl.'/employee-remarks', [
            '_token' => $remarksToken,
            'employee_remarks' => [
                '2026-12-11' => 'Ausflug mit Gruppe Nord',
            ],
        ]);
        self::assertResponseRedirects($tsUrl);

        $crawler2 = $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('Ausflug mit Gruppe Nord', $crawler2->filter('#employee-remark-2026-12-11')->attr('value'));
        self::assertSame(1, $crawler2->filter('button[data-clear-remark="employee-remark-2026-12-11"]')->count());

        // Clear own remark by submitting empty string
        $remarksToken2 = (string) $crawler2->filter('form[data-timesheet-remarks-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', $tsUrl.'/employee-remarks', [
            '_token' => $remarksToken2,
            'employee_remarks' => [
                '2026-12-11' => '',
            ],
        ]);
        self::assertResponseRedirects($tsUrl);

        $crawler3 = $this->client->request('GET', $tsUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('', (string) $crawler3->filter('#employee-remark-2026-12-11')->attr('value'));
        self::assertStringNotContainsString('Ausflug mit Gruppe Nord', (string) $this->client->getResponse()->getContent());
    }

    public function testFullYearCalendarSelfSickKarenzLimitAttestAndCancellationWorkflow(): void
    {
        $this->client->disableReboot();

        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-08 09:00:00', new \DateTimeZone('Europe/Berlin')));

        /** @var CreateCarrierHandler $carrierHandler */
        $carrierHandler = static::getContainer()->get(CreateCarrierHandler::class);
        $carrier = $carrierHandler->handle(new CreateCarrierCommand(
            name: 'Traeger 16F',
            defaultMaxKarenzDaysPerYear: 2,
        ));

        $facility = $this->createFacility('Kita Jahreskalender 16F', planningYear: 2026, carrierId: $carrier->getId());
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Sonnengruppe'));

        // Facility overrides Carrier default (2 -> 1)
        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            maxKarenzDaysPerYearOverride: 1,
            updateMaxKarenzDaysPerYearOverride: true,
        ));

        $staff1Id = StaffId::fromString('01950000-0000-7000-8000-000000016f11');
        $staff2Id = StaffId::fromString('01950000-0000-7000-8000-000000016f12');
        $publishedAt = new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord($staff1Id, 'Clara Eins', 'PN-11', $area->getId(), false, 5, 40.0, 30.0, 0.0, 0, 2.0, 2.0, 0, true),
                new StaffMemberRecord($staff2Id, 'Geheimer Kollege', 'PN-12', $area->getId(), false, 5, 40.0, 30.0, 0.0, 0, 2.0, 2.0, 1, true),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 24, // 2026-06-08..2026-06-12
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord($staff1Id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30))]),
                        new EmployeeWeekRecord($staff2Id, [2 => new DayEntryRecord(2, null, null, 'Urlaub')]),
                    ],
                    publishedAt: $publishedAt,
                    publishedByUserId: '01950000-0000-7000-8000-000000016f99',
                    publishedSnapshot: new PublishedWeekSnapshot([], [
                        new EmployeeWeekRecord($staff1Id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30))]),
                        new EmployeeWeekRecord($staff2Id, [2 => new DayEntryRecord(2, null, null, 'Urlaub')]),
                    ]),
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-16f@example.test',
            displayName: 'Leitung 16F',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $emp1 = $this->createUser(
            email: 'clara-16f@example.test',
            displayName: 'Clara Eins',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff1Id,
        );
        $emp2 = $this->createUser(
            email: 'kollege-16f@example.test',
            displayName: 'Geheimer Kollege',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff2Id,
        );

        // 1) Employee 1 views full-year capacity calendar for 2026 & 2027
        $this->loginUserWithMfa($emp1);
        $hubUrl = sprintf('/facilities/%s/requests', $facility->getIdString());
        $crawler2026 = $this->client->request('GET', $hubUrl.'?year=2026');
        self::assertResponseIsSuccessful();
        $html2026 = (string) $this->client->getResponse()->getContent();

        self::assertSame(12, $crawler2026->filter('.cap-month-card')->count());
        self::assertStringContainsString('Januar', $html2026);
        self::assertStringContainsString('Dezember', $html2026);
        self::assertStringContainsString('Karenztage 2026', $html2026);
        self::assertStringContainsString('0 / 1', $html2026);
        self::assertStringContainsString('calendar-action-dialog', $html2026);
        // Strict DSGVO & CSP checks
        self::assertStringNotContainsString('Geheimer Kollege', $html2026);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $html2026);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html2026);

        $crawler2027 = $this->client->request('GET', $hubUrl.'?year=2027');
        self::assertResponseIsSuccessful();
        self::assertSame(12, $crawler2027->filter('.cap-month-card')->count());

        // 2) Employee 1 submits 1-day Karenztag (KO) -> immediately written to schedule, Leitung notified
        $sickToken = (string) $crawler2026->filter('form[action$="/requests/sick/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/sick/submit', [
            '_token' => $sickToken,
            'sick_type' => 'sick_karenz',
            'start_date' => '2026-06-08',
            'end_date' => '2026-06-08',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');

        $snapAfterKo = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapAfterKo);
        $monNote = $snapAfterKo->weeks[0]->employeeRows[0]->days[1]->dayNote ?? null;
        self::assertSame('Karenztag', $monNote);

        // Colleague views schedule -> Clara's KO is strictly masked as "Abwesend" (never "Karenztag" or "KO") in the schedule table
        $this->loginUserWithMfa($emp2);
        $colleagueCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/24', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $colleagueTableText = $colleagueCrawler->filter('table.schedule-table tbody')->text();
        self::assertStringContainsString('Abwesend', $colleagueTableText);
        self::assertStringNotContainsString('Karenztag', $colleagueTableText);

        // 3) Employee 1 attempts a 2nd KO in same year -> rejected cleanly with KA hint!
        $this->loginUserWithMfa($emp1);
        $crawlerAfterKo = $this->client->request('GET', $hubUrl.'?year=2026');
        $sickToken2 = (string) $crawlerAfterKo->filter('form[action$="/requests/sick/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/sick/submit', [
            '_token' => $sickToken2,
            'sick_type' => 'sick_karenz',
            'start_date' => '2026-06-09',
            'end_date' => '2026-06-09',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');
        $crawlerRejectedKo = $this->client->followRedirect();
        self::assertStringContainsString('Krank (Attest)', $crawlerRejectedKo->text());

        /** @var SickLeaveRecordRepositoryInterface $sickRepo */
        $sickRepo = static::getContainer()->get(SickLeaveRecordRepositoryInterface::class);
        $karenzRecords = $sickRepo->findActiveKarenzByFacility($facility->getId());
        self::assertCount(1, $karenzRecords);
        $koRecordId = $karenzRecords[0]->getId();
        self::assertNull($karenzRecords[0]->getNote());

        // 4) Leitung sees KO on approvals tab and clicks "Attest verlangen" with encrypted note -> KO becomes KA!
        $this->loginUserWithMfa($leitung);
        $approvalsCrawler = $this->client->request('GET', $hubUrl.'?tab=approvals');
        self::assertResponseIsSuccessful();
        $certTrigger = $approvalsCrawler->filter('[data-require-cert-trigger]')->first();
        $certToken = (string) $certTrigger->attr('data-require-cert-token');
        self::assertNotSame('', $certToken);

        $this->client->request('POST', sprintf('%s/sick/%s/require-certificate', $hubUrl, $koRecordId), [
            '_token' => $certToken,
            'certificate_note' => 'Bitte eAU ab heute nachreichen',
            'return_tab' => 'approvals',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=approvals');

        // Verify raw SQL encryption (v2:) of certificate_request_note!
        $rawCertNote = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT certificate_request_note FROM sick_leave_records WHERE id = ?',
            [$koRecordId],
        );
        self::assertStringStartsWith('v2:', $rawCertNote);
        self::assertStringNotContainsString('eAU', $rawCertNote);

        // Verify schedule switched KO -> KA and Karenztag quota is freed!
        $this->entityManager->clear();
        $updatedSick = $sickRepo->findById($koRecordId);
        self::assertNotNull($updatedSick);
        self::assertSame(SickLeaveType::KrankMitAttest, $updatedSick->getSickLeaveType());
        self::assertSame('Bitte eAU ab heute nachreichen', $updatedSick->getCertificateRequestNote());

        $snapAfterCert = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapAfterCert);
        self::assertSame('Krank mit Attest', $snapAfterCert->weeks[0]->employeeRows[0]->days[1]->dayNote ?? null);

        /** @var NotificationRepositoryInterface $notifRepo */
        $notifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        $emp1NotifTypes = array_map(
            static fn (NotificationEntity $n): NotificationType => $n->getType(),
            $notifRepo->findForUser($emp1->getId(), false, 20),
        );
        self::assertContains(NotificationType::SickCertificateRequested, $emp1NotifTypes);

        // 5) Cancellation request flow for an approved Urlaub absence
        $this->loginUserWithMfa($emp1);
        $hubCrawler3 = $this->client->request('GET', $hubUrl.'?year=2026');
        // Karenztag quota freed -> back to 0 / 1!
        self::assertStringContainsString('0 / 1', (string) $this->client->getResponse()->getContent());

        $absToken = (string) $hubCrawler3->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $hubUrl.'/submit', [
            '_token' => $absToken,
            'type' => 'urlaub',
            'start_date' => '2026-06-11',
            'end_date' => '2026-06-12',
            'employee_note' => 'Kurzurlaub',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');

        /** @var AbsenceRequestRepositoryInterface $absRepo */
        $absRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $empRequests = $absRepo->findByFacilityAndStaff($facility->getId(), $staff1Id);
        self::assertCount(1, $empRequests);
        $vacReqId = $empRequests[0]->getId();

        // Leitung approves Urlaub
        $this->loginUserWithMfa($leitung);
        $appCrawler2 = $this->client->request('GET', $hubUrl.'?tab=approvals');
        $approveToken = (string) $appCrawler2->filter(sprintf('form[action$="/requests/%s/decide"] input[name="_token"]', $vacReqId))->attr('value');
        $this->client->request('POST', sprintf('%s/%s/decide', $hubUrl, $vacReqId), [
            '_token' => $approveToken,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=approvals');

        // Employee submits cancellation request with encrypted note
        $this->loginUserWithMfa($emp1);
        $hubCrawler4 = $this->client->request('GET', $hubUrl.'?year=2026');
        $cancelBtn = $hubCrawler4->filter('[data-cancel-request-trigger]')->first();
        $cancelToken = (string) $cancelBtn->attr('data-cancel-token');
        self::assertNotSame('', $cancelToken);

        $this->client->request('POST', sprintf('%s/%s/cancel-request', $hubUrl, $vacReqId), [
            '_token' => $cancelToken,
            'cancellation_reason' => 'Reise verschoben, arbeite gerne',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=requests');

        // Verify raw SQL encryption (v2:) of cancellation_reason!
        $rawCancelReason = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT cancellation_reason FROM absence_requests WHERE id = ?',
            [$vacReqId],
        );
        self::assertStringStartsWith('v2:', $rawCancelReason);
        self::assertStringNotContainsString('Reise', $rawCancelReason);

        // Leitung approves cancellation with 1 click -> Urlaub removed from schedule & balance restored!
        $this->loginUserWithMfa($leitung);
        $appCrawler3 = $this->client->request('GET', $hubUrl.'?tab=approvals');
        $cancelDecideToken = (string) $appCrawler3->filter(sprintf('form[action$="/requests/%s/cancel-decide"] input[name="_token"]', $vacReqId))->attr('value');
        $this->client->request('POST', sprintf('%s/%s/cancel-decide', $hubUrl, $vacReqId), [
            '_token' => $cancelDecideToken,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects($hubUrl.'?tab=approvals');

        $this->entityManager->clear();
        $cancelledReq = $absRepo->findById($vacReqId);
        self::assertNotNull($cancelledReq);
        self::assertSame(AbsenceRequestStatus::Cancelled, $cancelledReq->getStatus());

        $snapAfterCancel = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapAfterCancel);
        $emp1Days = $snapAfterCancel->weeks[0]->employeeRows[0]->days;
        self::assertArrayNotHasKey(4, $emp1Days);
        self::assertArrayNotHasKey(5, $emp1Days);

        $emp1NotifTypes2 = array_map(
            static fn (NotificationEntity $n): NotificationType => $n->getType(),
            $notifRepo->findForUser($emp1->getId(), false, 20),
        );
        self::assertContains(NotificationType::AbsenceCancellationApproved, $emp1NotifTypes2);
    }
}
