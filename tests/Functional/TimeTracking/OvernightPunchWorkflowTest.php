<?php

declare(strict_types=1);

namespace App\Tests\Functional\TimeTracking;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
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
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\DomCrawler\Crawler;

final class OvernightPunchWorkflowTest extends DatabaseWebTestCase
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

    public function testLiveOvernightPunchingKioskTimesheetPdfCalendarRestPeriodAndCutoff(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-17 20:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger Phase 16J');
        $facility = $this->createFacility(
            name: 'Wohngruppe Nachtdienst 16J',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Nachtdienst'));

        $staff1Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000016f01');
        $staff2Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000016f02');
        $week51 = IsoWeek::fromDate(new \DateTimeImmutable('2026-12-17'));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staff1Id,
                    displayName: 'Nora Nachtschicht',
                    personnelNumber: 'PN-16J1',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staff2Id,
                    displayName: 'Otto Offen',
                    personnelNumber: 'PN-16J2',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $week51->week,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staff1Id,
                            days: [
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 0)),
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 0)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-12-10 09:00:00', $berlin)),
            ],
        ));

        $employee1 = $this->createUser(
            email: 'nora.16j@example.test',
            displayName: 'Nora Nachtschicht',
            plainPassword: 'TestPassword16J!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
            linkedStaffId: $staff1Id,
        );
        $employee2 = $this->createUser(
            email: 'otto.16j@example.test',
            displayName: 'Otto Offen',
            plainPassword: 'TestPassword16J!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
            linkedStaffId: $staff2Id,
        );
        $manager = $this->createUser(
            email: 'leitung.16j@example.test',
            displayName: 'Leitung 16J',
            plainPassword: 'TestPassword16J!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
        );

        $facilityIdStr = $facility->getId()->toString();

        // 1. Employee 1 clocks in at 2026-12-17 20:00
        $this->client->loginUser($employee1);
        $crawler = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertResponseIsSuccessful();
        $punchToken = $this->extractFormToken($crawler, 'check_in');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // Employee 2 also clocks in at 2026-12-17 20:00 (will forget to punch out past 16h)
        $this->client->loginUser($employee2);
        $crawler2 = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $punchToken2 = $this->extractFormToken($crawler2, 'check_in');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $punchToken2,
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // 2. Advance clock past midnight to 2026-12-18 02:00 (6h elapsed <= 16h)
        $clock->setNow(new \DateTimeImmutable('2026-12-18 02:00:00', $berlin));
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($employee1);

        // Personal Clock shows active overnight shift badge & ZERO forgotten punch-out warning
        $clockAfterMidnight = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $clockAfterMidnight->filter('[data-open-past-punches-banner]'));
        $badge = $clockAfterMidnight->filter('[data-active-overnight-badge]');
        self::assertCount(1, $badge);
        self::assertStringContainsString('Nachtschicht vom 17.12.2026 (laeuft seit 20:00)', $badge->text());

        // Kiosk Punch shows active overnight shift badge, ZERO forgotten punch-out warning, AND ZERO external links inside the punch surface!
        $kioskCrawler = $this->client->request('GET', '/kiosk/'.$facilityIdStr.'/punch');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $kioskCrawler->filter('.kiosk-punch-surface a[href]'), 'Kiosk Hard Firewall violation: links found in punch surface.');
        self::assertCount(0, $kioskCrawler->filter('.kiosk-punch-shell a[href*="/schedule"], .kiosk-punch-shell a[href*="/requests"]'));
        self::assertCount(0, $kioskCrawler->filter('[data-open-past-punches-banner]'));
        self::assertStringContainsString(
            'Nachtschicht vom 17.12.2026 (laeuft seit 20:00)',
            $kioskCrawler->filter('[data-active-overnight-badge]')->text(),
        );

        // 3. Employee 1 takes a 30-min break (02:00-02:30) via Kiosk and checks out at 04:30 via Personal Clock
        $kioskBreakToken = $this->extractFormToken($kioskCrawler, 'start_break');
        $this->client->request('POST', '/kiosk/'.$facilityIdStr.'/punch', [
            '_token' => $kioskBreakToken,
            'action' => 'start_break',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facilityIdStr.'/punch');

        $clock->setNow(new \DateTimeImmutable('2026-12-18 02:30:00', $berlin));
        $kioskOnBreak = $this->client->request('GET', '/kiosk/'.$facilityIdStr.'/punch');
        $kioskEndBreakToken = $this->extractFormToken($kioskOnBreak, 'end_break');
        $this->client->request('POST', '/kiosk/'.$facilityIdStr.'/punch', [
            '_token' => $kioskEndBreakToken,
            'action' => 'end_break',
        ]);
        self::assertResponseRedirects('/kiosk/'.$facilityIdStr.'/punch');

        $clock->setNow(new \DateTimeImmutable('2026-12-18 04:30:00', $berlin));
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($employee1);
        $beforeCheckout = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $checkoutToken = $this->extractFormToken($beforeCheckout, 'check_out');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $checkoutToken,
            'action' => 'check_out',
            'billing_start_choice' => 'physical',
            'billing_end_choice' => 'physical',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // 4. Verify Timesheet HTML (Dec 17 = 20:00-24:00 + Nachtuebergreifend (Folgetag), Dec 18 = 00:00-04:30 + Nachtuebergreifend (Vortag), NOT Nicht gestempelt!)
        $clock->setNow(new \DateTimeImmutable('2026-12-19 10:00:00', $berlin));
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($employee1);
        $timesheetCrawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facilityIdStr, $staff1Id->toString()),
        );
        self::assertResponseIsSuccessful();

        $dec17RowText = $this->findTableRowText($timesheetCrawler, '17.12.2026');
        self::assertStringContainsString('20:00-24:00', $dec17RowText);
        self::assertStringContainsString('Nachtuebergreifend (Folgetag)', $dec17RowText);

        $dec18RowText = $this->findTableRowText($timesheetCrawler, '18.12.2026');
        self::assertStringContainsString('00:00-04:30', $dec18RowText);
        self::assertStringContainsString('02:00-02:30', $dec18RowText);
        self::assertStringContainsString('Nachtuebergreifend (Vortag)', $dec18RowText);
        self::assertStringNotContainsString('Nicht gestempelt', $dec18RowText);

        // Single DIN A4 PDF still renders on EXACT 1 page!
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/timesheet/%s/2026/12/pdf', $facilityIdStr, $staff1Id->toString()),
        );
        self::assertResponseIsSuccessful();
        $pdfBytes = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $pdfBytes);
        self::assertSame(1, $this->countPdfPages($pdfBytes), 'December overnight timesheet PDF must fit on 1 DIN A4 page.');

        // Personal Calendar reflects both Dec 17 and Dec 18
        $calendarCrawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/calendar/month/2026/12/%s', $facilityIdStr, $staff1Id->toString()),
        );
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('20:00-24:00', $calendarCrawler->filter('#day-2026-12-17')->text());
        self::assertStringContainsString('00:00-04:30', $calendarCrawler->filter('#day-2026-12-18')->text());

        // 5. Rest-period violation check: Employee 1 re-clocks in at 2026-12-18 10:00 (5.5h < 11h after 04:30 checkout!)
        $clock->setNow(new \DateTimeImmutable('2026-12-18 10:00:00', $berlin));
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($employee1);
        $clockPage = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $reCheckInToken = $this->extractFormToken($clockPage, 'check_in');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $reCheckInToken,
            'action' => 'check_in',
            'billing_start_choice' => 'physical',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');
        $afterReCheckIn = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ruhezeit unterschritten', $afterReCheckIn->text());

        // 6. Advance clock to 2026-12-18 13:00 (17h since 20:00 -> past 16h cutoff!)
        $clock->setNow(new \DateTimeImmutable('2026-12-18 13:00:00', $berlin));

        // Employee 2 (never checked out) now gets forgotten punch-out warning!
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($employee2);
        $emp2Clock = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $emp2Clock->filter('[data-open-past-punches-banner]'));
        self::assertCount(0, $emp2Clock->filter('[data-active-overnight-badge]'));

        // Manager Overview shows Employee 2 in openPastRecords AND Employee 1's RestPeriodViolation management alert!
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($manager);
        $overviewCrawler = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking/overview?month=2026-12');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $overviewCrawler->filter('[data-open-past-overview-section]'));
        self::assertStringContainsString('Otto Offen', $overviewCrawler->filter('[data-open-past-overview-section]')->text());
        self::assertCount(1, $overviewCrawler->filter('[data-management-alerts]'));
        self::assertStringContainsString('Ruhezeit unterschritten', $overviewCrawler->filter('[data-management-alerts]')->text());
    }

    public function testYearBoundarySpilloverAndRetroactiveEditAndTimeCorrectionOvernight(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-05 10:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger Jahreswechsel 16J');
        $facility = $this->createFacility(
            name: 'Kita Silvester 16J',
            planningYear: 2027,
            carrierId: $carrier->getId(),
        );
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2027,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000016f09');
        $staffMember = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Silvia Silvester',
            personnelNumber: 'PN-16J9',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        foreach ([2026, 2027] as $yr) {
            $workspaceRepo->save(new WorkspaceSnapshot(
                facilityId: $facility->getId(),
                planningYear: $yr,
                facilityName: $facility->getName(),
                facilityType: $facility->getType(),
                breakCalculationSetting: BreakCalculationSetting::MinuteExact,
                staffMembers: [$staffMember],
                weeks: [],
            ));
        }

        // Seed 2026-12-31 20:00 -> 2027-01-01 04:30 checked-out overnight shift
        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $calculator = new TrackedWorkTimeCalculator();
        $nyeSegments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-31 20:00:00', $berlin),
                new \DateTimeImmutable('2027-01-01 04:30:00', $berlin),
            ),
        ];
        $nyeRecord = new TimeRecordEntity(
            id: '0194a3b2-c4d5-7e8f-9a0b-000000016f99',
            facilityId: $facility->getId(),
            staffId: $staffId,
            workDate: new \DateTimeImmutable('2026-12-31 00:00:00', $berlin),
            now: new \DateTimeImmutable('2027-01-01 04:30:00', $berlin),
        );
        $nyeRecord->applyPunchTransition(
            newState: new PunchState(PunchSessionStatus::CheckedOut, $nyeSegments, []),
            calculation: $calculator->calculate($nyeSegments, [], false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2027-01-01 04:30:00', $berlin),
        );
        $timeRecordRepo->save($nyeRecord);

        $employee = $this->createUser(
            email: 'silvia.16j@example.test',
            displayName: 'Silvia Silvester',
            plainPassword: 'TestPassword16J!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
            linkedStaffId: $staffId,
        );
        $manager = $this->createUser(
            email: 'leitung.nye.16j@example.test',
            displayName: 'Leitung Silvester',
            plainPassword: 'TestPassword16J!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
        );

        $facilityIdStr = $facility->getId()->toString();

        // 1. Verify Dec 2026 timesheet shows 20:00-24:00 on 31.12.2026 AND Jan 2027 shows 00:00-04:30 on 01.01.2027!
        $this->client->loginUser($manager);
        $dec2026 = $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facilityIdStr, $staffId->toString()),
        );
        self::assertResponseIsSuccessful();
        $dec31Row = $this->findTableRowText($dec2026, '31.12.2026');
        self::assertStringContainsString('20:00-24:00', $dec31Row);
        self::assertStringContainsString('Nachtuebergreifend (Folgetag)', $dec31Row);

        $jan2027 = $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/timesheet/%s/2027/1', $facilityIdStr, $staffId->toString()),
        );
        self::assertResponseIsSuccessful();
        $jan01Row = $this->findTableRowText($jan2027, '01.01.2027');
        self::assertStringContainsString('00:00-04:30', $jan01Row);
        self::assertStringContainsString('Nachtuebergreifend (Vortag)', $jan01Row);

        // 2. Retroactive edit: 20:00-04:30 WITHOUT checkbox rejected; WITH block1_ends_next_day=1 succeeds!
        $overview = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking/overview?month=2027-01&status=all');
        self::assertResponseIsSuccessful();
        $editToken = (string) $overview->filter('form[data-retro-edit-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/records/edit', [
            '_token' => $editToken,
            'staff_id' => $staffId->toString(),
            'work_date' => '2027-01-03',
            'block1_start' => '20:00',
            'block1_end' => '04:30',
            'stamped_break_minutes' => '30',
            'reason' => 'Nachtschicht ohne Haken testen',
        ]);
        self::assertResponseRedirects();
        $afterReject = $this->client->followRedirect();
        self::assertStringContainsString('Endzeit muss nach der Startzeit liegen', $afterReject->text());

        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/records/edit', [
            '_token' => $editToken,
            'staff_id' => $staffId->toString(),
            'work_date' => '2027-01-03',
            'block1_start' => '20:00',
            'block1_end' => '04:30',
            'block1_ends_next_day' => '1',
            'stamped_break_minutes' => '30',
            'reason' => 'Nachtschicht am 03.01. vollstaendig nachgetragen',
            'return_month' => '2027-01',
            'return_status' => 'all',
        ]);
        self::assertResponseRedirects();
        $afterAccept = $this->client->followRedirect();
        self::assertStringContainsString('20:00-04:30 (+1)', $afterAccept->text());

        // 3. Time correction request: 20:00-04:30 WITHOUT checkbox rejected; WITH proposed_ends_next_day=1 succeeds!
        $this->client->loginUser($employee);
        $changesCrawler = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/schedule/changes');
        self::assertResponseIsSuccessful();
        $tcToken = (string) $changesCrawler->filter('#time-correction-form input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/requests/time-correction/submit', [
            '_token' => $tcToken,
            'return_to' => 'schedule_changes',
            'work_date' => '2027-01-04',
            'proposed_start_time' => '20:00',
            'proposed_end_time' => '04:30',
            'proposed_break_minutes' => '30',
            'reason' => 'Nachtschicht ohne Folgetag-Haken',
        ]);
        self::assertResponseRedirects();
        $tcRejected = $this->client->followRedirect();
        self::assertStringContainsString('Endzeit muss nach der Startzeit liegen', $tcRejected->text());

        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/requests/time-correction/submit', [
            '_token' => $tcToken,
            'return_to' => 'schedule_changes',
            'work_date' => '2027-01-04',
            'proposed_start_time' => '20:00',
            'proposed_end_time' => '04:30',
            'proposed_ends_next_day' => '1',
            'proposed_break_minutes' => '30',
            'reason' => 'Nachtschicht-Korrektur mit Folgetag',
        ]);
        self::assertResponseRedirects();
        $tcAccepted = $this->client->followRedirect();
        self::assertStringContainsString('20:00-04:30 (+1 Tag)', $tcAccepted->text());
    }

    public function testMultiBlockOvernightAndExplicitYesterdayCheckoutPastSixteenHours(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-28 07:30:00', $berlin));

        $carrier = $this->createCarrier('Traeger Overnight Fix');
        $facility = $this->createFacility(
            name: 'Kita Mitternacht Fix',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        $staff1Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000029a01');
        $staff2Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000029a02');
        $staff3Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000029a03');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staff1Id,
                    displayName: 'Mina Mehrfachblock',
                    personnelNumber: 'PN-29A1',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staff2Id,
                    displayName: 'Lukas Langschicht',
                    personnelNumber: 'PN-29A2',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staff3Id,
                    displayName: 'Tanja TabOffen',
                    personnelNumber: 'PN-29A3',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 2,
                    isActive: true,
                ),
            ],
            weeks: [],
        ));

        $emp1 = $this->createUser(
            email: 'mina.29a@example.test',
            displayName: 'Mina Mehrfachblock',
            plainPassword: 'TestPassword29A!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
            linkedStaffId: $staff1Id,
        );
        $emp2 = $this->createUser(
            email: 'lukas.29a@example.test',
            displayName: 'Lukas Langschicht',
            plainPassword: 'TestPassword29A!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
            linkedStaffId: $staff2Id,
        );
        $emp3 = $this->createUser(
            email: 'tanja.29a@example.test',
            displayName: 'Tanja TabOffen',
            plainPassword: 'TestPassword29A!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
            linkedStaffId: $staff3Id,
        );

        $facilityIdStr = $facility->getId()->toString();

        // 1. Employee 1 works Block 1 (07:30-12:00) and then checks in for Block 2 (22:00) on 2026-12-28
        $this->client->loginUser($emp1);
        $c1 = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($c1, 'check_in'),
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // Employee 2 checks in at 07:30 (single long shift > 16h after midnight)
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp2);
        $c2 = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($c2, 'check_in'),
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // Employee 3 checks in at 07:30 (will leave browser tab open past midnight and submit normal check_out)
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp3);
        $c3 = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($c3, 'check_in'),
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // Employee 1 checks out Block 1 at 12:00
        $clock->setNow(new \DateTimeImmutable('2026-12-28 12:00:00', $berlin));
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp1);
        $c1Mid = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($c1Mid, 'check_out'),
            'action' => 'check_out',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // Employee 1 checks in Block 2 at 22:00
        $clock->setNow(new \DateTimeImmutable('2026-12-28 22:00:00', $berlin));
        $c1Eve = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($c1Eve, 'check_in'),
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // Employee 2 starts a break at 23:50
        $clock->setNow(new \DateTimeImmutable('2026-12-28 23:50:00', $berlin));
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp2);
        $c2Brk = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($c2Brk, 'start_break'),
            'action' => 'start_break',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // 2. Advance past midnight to 2026-12-29 02:42 (19h 12m since 07:30, 4h 42m since 22:00!)
        $clock->setNow(new \DateTimeImmutable('2026-12-29 02:42:00', $berlin));

        // Scenario A: Employee 1 (multi-block) automatically binds to Block 2 (22:00) on BOTH personal clock and Kiosk!
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp1);
        $c1Night = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $c1Night->filter('[data-open-past-punches-banner]'));
        self::assertStringContainsString(
            'Nachtschicht vom 28.12.2026 (laeuft seit 22:00)',
            $c1Night->filter('[data-active-overnight-badge]')->text(),
        );
        $c1CheckoutBtn = $c1Night->filter('form input[name="action"][value="check_out"]')->ancestors()->filter('form')->filter('button[type="submit"]');
        self::assertNull($c1CheckoutBtn->attr('disabled'), 'Multi-block overnight checkout button must be enabled.');

        $kiosk1 = $this->client->request('GET', '/kiosk/'.$facilityIdStr.'/punch');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Nachtschicht vom 28.12.2026 (laeuft seit 22:00)',
            $kiosk1->filter('[data-active-overnight-badge]')->text(),
        );

        // Employee 1 checks out cleanly at 02:42
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($c1Night, 'check_out'),
            'action' => 'check_out',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // Verify Employee 1's timesheet splits Dec 28 (07:30-12:00 + 22:00-24:00) and Dec 29 (00:00-02:42)
        $ts1 = $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facilityIdStr, $staff1Id->toString()),
        );
        self::assertResponseIsSuccessful();
        $dec28Row = $this->findTableRowText($ts1, '28.12.2026');
        self::assertStringContainsString('07:30-12:00', $dec28Row);
        self::assertStringContainsString('22:00-24:00', $dec28Row);
        $dec29Row = $this->findTableRowText($ts1, '29.12.2026');
        self::assertStringContainsString('00:00-02:42', $dec29Row);

        // Scenario B: Employee 2 (> 16h single block, currently OnBreak) gets explicit end_break & check_out via accessible <dialog>!
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp2);
        $c2Night = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $c2Night->filter('[data-open-past-punches-banner]'));
        $c2EndBreakTrigger = $c2Night->filter('[data-past-overnight-end-break-trigger]');
        self::assertCount(1, $c2EndBreakTrigger);
        $c2DialogId = (string) $c2EndBreakTrigger->attr('data-dialog-open');
        self::assertNotSame('', $c2DialogId);
        $c2Dialog = $c2Night->filter('dialog#'.$c2DialogId.'.app-dialog[data-past-overnight-close-dialog]');
        self::assertCount(1, $c2Dialog);
        self::assertStringContainsString('Pause vom Vortag wirklich jetzt beenden?', $c2Dialog->text());
        self::assertStringContainsString('28.12.2026', $c2Dialog->text());
        self::assertStringContainsString('vergessen haben auszustempeln', $c2Dialog->text());
        self::assertStringContainsString('Zeitkorrektur', $c2Dialog->text());
        self::assertCount(1, $c2Dialog->filter('button[data-dialog-close]'));
        self::assertCount(1, $c2Dialog->filter('[data-past-overnight-end-break]'));

        $emp2PastForm = $c2Dialog->filter('form')->first();
        $emp2TargetRecordId = (string) $emp2PastForm->filter('input[name="target_record_id"]')->attr('value');
        self::assertNotSame('', $emp2TargetRecordId);

        // Kiosk also exposes the accessible <dialog> for explicit past end_break with ZERO external links (Kiosk Hard Firewall!)
        $kiosk2 = $this->client->request('GET', '/kiosk/'.$facilityIdStr.'/punch');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $kiosk2->filter('.kiosk-punch-surface a[href], [data-open-past-punches-banner] a[href], [data-past-overnight-close-dialog] a[href]'));
        self::assertCount(0, $kiosk2->filter('.kiosk-punch-shell a[href*="/schedule"], .kiosk-punch-shell a[href*="/requests"]'));
        $kiosk2Trigger = $kiosk2->filter('[data-past-overnight-end-break-trigger]');
        self::assertCount(1, $kiosk2Trigger);
        $kiosk2Dialog = $kiosk2->filter('dialog#'.$kiosk2Trigger->attr('data-dialog-open').'.app-dialog[data-past-overnight-close-dialog]');
        self::assertCount(1, $kiosk2Dialog);
        self::assertStringContainsString('Pause vom Vortag wirklich jetzt beenden?', $kiosk2Dialog->text());
        self::assertStringContainsString('melden Sie sich bei Ihrer Leitung', $kiosk2Dialog->text());
        self::assertCount(0, $kiosk2Dialog->filter('a[href]'));
        $kiosk2EndBreakForm = $kiosk2Dialog->filter('form')->first();
        $this->client->request('POST', '/kiosk/'.$facilityIdStr.'/punch', [
            '_token' => (string) $kiosk2EndBreakForm->filter('input[name="_token"]')->attr('value'),
            'action' => 'end_break',
            'target_record_id' => $emp2TargetRecordId,
        ]);
        self::assertResponseRedirects('/kiosk/'.$facilityIdStr.'/punch');

        // IDOR protection: Employee 1 MUST NOT be able to close Employee 2's open yesterday record!
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp1);
        $c1TokenPage = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $emp1Csrf = $this->extractFormToken($c1TokenPage, 'check_in');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $emp1Csrf,
            'action' => 'check_out',
            'target_record_id' => $emp2TargetRecordId,
        ]);
        self::assertResponseStatusCodeSame(404);

        // Employee 2 now sees checkout trigger & confirmation dialog on both personal clock and Kiosk; invalid action=check_in with target_record_id is rejected
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp2);
        $c2WorkingPast = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $c2CheckoutTrigger = $c2WorkingPast->filter('[data-past-overnight-checkout-trigger]');
        self::assertCount(1, $c2CheckoutTrigger);
        $c2CheckoutDialog = $c2WorkingPast->filter('dialog#'.$c2CheckoutTrigger->attr('data-dialog-open').'.app-dialog[data-past-overnight-close-dialog]');
        self::assertCount(1, $c2CheckoutDialog);
        self::assertStringContainsString('Vortag wirklich zur aktuellen Uhrzeit auschecken?', $c2CheckoutDialog->text());
        self::assertStringContainsString('vergessen haben auszustempeln', $c2CheckoutDialog->text());
        self::assertCount(1, $c2CheckoutDialog->filter('[data-past-overnight-checkout]'));
        $c2CheckoutForm = $c2CheckoutDialog->filter('form')->first();
        $c2Token = (string) $c2CheckoutForm->filter('input[name="_token"]')->attr('value');

        $kiosk2WorkingPast = $this->client->request('GET', '/kiosk/'.$facilityIdStr.'/punch');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $kiosk2WorkingPast->filter('.kiosk-punch-surface a[href], [data-open-past-punches-banner] a[href], [data-past-overnight-close-dialog] a[href]'));
        self::assertCount(0, $kiosk2WorkingPast->filter('.kiosk-punch-shell a[href*="/schedule"], .kiosk-punch-shell a[href*="/requests"]'));
        $kiosk2CheckoutDialog = $kiosk2WorkingPast->filter('dialog.app-dialog[data-past-overnight-close-dialog]');
        self::assertCount(1, $kiosk2CheckoutDialog);
        self::assertStringContainsString('Vortag wirklich zur aktuellen Uhrzeit auschecken?', $kiosk2CheckoutDialog->text());
        self::assertStringContainsString('melden Sie sich bei Ihrer Leitung', $kiosk2CheckoutDialog->text());
        self::assertCount(1, $kiosk2CheckoutDialog->filter('[data-past-overnight-checkout]'));

        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $c2Token,
            'action' => 'check_in',
            'target_record_id' => $emp2TargetRecordId,
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');
        $afterInvalidAction = $this->client->followRedirect();
        self::assertCount(1, $afterInvalidAction->filter('[data-past-overnight-checkout]'));

        // Employee 2 confirms "Ja, jetzt auschecken" -> closes yesterday's shift cleanly!
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $c2Token,
            'action' => 'check_out',
            'target_record_id' => $emp2TargetRecordId,
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');
        $afterEmp2Checkout = $this->client->followRedirect();
        self::assertCount(0, $afterEmp2Checkout->filter('[data-open-past-punches-banner]'));

        // Scenario C: Employee 3 kept tab open before midnight (> 16h) and clicks regular check_out without target_record_id
        $clock->setNow(new \DateTimeImmutable('2026-12-28 23:55:00', $berlin));
        $this->client->getCookieJar()->clear();
        $this->client->loginUser($emp3);
        $c3BeforeMidnight = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertResponseIsSuccessful();
        $staleTabCheckoutToken = $this->extractFormToken($c3BeforeMidnight, 'check_out');

        $clock->setNow(new \DateTimeImmutable('2026-12-29 02:42:00', $berlin));
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $staleTabCheckoutToken,
            'action' => 'check_out',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');
        $afterEmp3Checkout = $this->client->followRedirect();
        self::assertCount(0, $afterEmp3Checkout->filter('[data-open-past-punches-banner]'));
        self::assertStringContainsString('erfolgreich gespeichert', $afterEmp3Checkout->text());

        // Scenario D: Open record from 2+ days ago (2026-12-26) MUST NOT expose checkout button and MUST reject direct POST
        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $staleOldRecord = new TimeRecordEntity(
            id: '0194a3b2-c4d5-7e8f-9a0b-000000029a99',
            facilityId: $facility->getId(),
            staffId: $staff3Id,
            workDate: new \DateTimeImmutable('2026-12-26 00:00:00', $berlin),
            now: new \DateTimeImmutable('2026-12-26 20:00:00', $berlin),
        );
        $staleOldRecord->applyPunchTransition(
            newState: new PunchState(
                PunchSessionStatus::Working,
                [new TimeInterval(new \DateTimeImmutable('2026-12-26 20:00:00', $berlin), null)],
                [],
            ),
            calculation: (new TrackedWorkTimeCalculator())->calculate([], [], false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2026-12-26 20:00:00', $berlin),
        );
        $timeRecordRepo->save($staleOldRecord);

        $c3OldCheck = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertCount(1, $c3OldCheck->filter('[data-open-past-punches-banner]'));
        self::assertCount(0, $c3OldCheck->filter('[data-past-overnight-checkout]'));

        $c3FreshToken = $this->extractFormToken($c3OldCheck, 'check_in');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $c3FreshToken,
            'action' => 'check_out',
            'target_record_id' => $staleOldRecord->getId(),
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');
        $afterStaleReject = $this->client->followRedirect();
        self::assertStringContainsString('nicht mehr direkt abgeschlossen werden', $afterStaleReject->text());
    }

    public function testOverlapGuardBlocksYesterdayCloseOnceTodayHasAnyPunch(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-28 08:00:00', $berlin));

        $carrier = $this->createCarrier('Traeger Overlap Guard');
        $facility = $this->createFacility(
            name: 'Kita Ueberlappungsschutz',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000029b01');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Oskar Overlap',
                    personnelNumber: 'PN-29B1',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
            weeks: [],
        ));

        $employee = $this->createUser(
            email: 'oskar.29b@example.test',
            displayName: 'Oskar Overlap',
            plainPassword: 'TestPassword29B!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            carrierId: $carrier->getId(),
            linkedStaffId: $staffId,
        );

        $facilityIdStr = $facility->getId()->toString();

        // 1. Employee clocks in yesterday at 08:00 and forgets to clock out
        $this->client->loginUser($employee);
        $day1Page = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($day1Page, 'check_in'),
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // 2. Next morning at 08:30 (24.5h elapsed -> > 16h, <= 36h): dialog is visible before today starts
        $clock->setNow(new \DateTimeImmutable('2026-12-29 08:30:00', $berlin));
        $morningBeforeCheckIn = $this->client->request('GET', '/facilities/'.$facilityIdStr.'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $morningBeforeCheckIn->filter('[data-past-overnight-checkout-trigger]'));
        $dialogBefore = $morningBeforeCheckIn->filter('dialog.app-dialog[data-past-overnight-close-dialog]');
        self::assertCount(1, $dialogBefore);
        $yesterdayRecordId = (string) $dialogBefore->filter('input[name="target_record_id"]')->attr('value');
        self::assertNotSame('', $yesterdayRecordId);

        // 3. Employee clocks in for TODAY at 08:30
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $this->extractFormToken($morningBeforeCheckIn, 'check_in'),
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');

        // 4. Personal Clock: direct checkout trigger & dialog MUST disappear, overlap hint MUST appear!
        $afterTodayCheckIn = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $afterTodayCheckIn->filter('[data-open-past-punches-banner]'));
        self::assertCount(0, $afterTodayCheckIn->filter('[data-past-overnight-checkout-trigger]'));
        self::assertCount(0, $afterTodayCheckIn->filter('[data-past-overnight-close-dialog]'));
        self::assertCount(1, $afterTodayCheckIn->filter('[data-past-overnight-overlap-hint]'));
        self::assertStringContainsString('Zeitkorrektur', $afterTodayCheckIn->filter('[data-past-overnight-overlap-hint]')->text());

        // 5. Kiosk: direct checkout trigger & dialog MUST disappear, Leitung hint appears, ZERO external links!
        $kioskAfterCheckIn = $this->client->request('GET', '/kiosk/'.$facilityIdStr.'/punch');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $kioskAfterCheckIn->filter('.kiosk-punch-surface a[href], [data-open-past-punches-banner] a[href], [data-past-overnight-close-dialog] a[href]'));
        self::assertCount(0, $kioskAfterCheckIn->filter('.kiosk-punch-shell a[href*="/schedule"], .kiosk-punch-shell a[href*="/requests"]'));
        self::assertCount(1, $kioskAfterCheckIn->filter('[data-open-past-punches-banner]'));
        self::assertCount(0, $kioskAfterCheckIn->filter('[data-past-overnight-checkout-trigger]'));
        self::assertCount(0, $kioskAfterCheckIn->filter('[data-past-overnight-close-dialog]'));
        self::assertCount(1, $kioskAfterCheckIn->filter('[data-past-overnight-overlap-hint]'));
        self::assertStringContainsString('Leitung', $kioskAfterCheckIn->filter('[data-past-overnight-overlap-hint]')->text());

        // 6. Direct crafted POST targeting yesterday's open record MUST be rejected cleanly!
        $todayCheckoutToken = $this->extractFormToken($afterTodayCheckIn, 'check_out');
        $this->client->request('POST', '/facilities/'.$facilityIdStr.'/time-tracking/punch', [
            '_token' => $todayCheckoutToken,
            'action' => 'check_out',
            'target_record_id' => $yesterdayRecordId,
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityIdStr.'/time-tracking');
        $afterCraftedReject = $this->client->followRedirect();
        self::assertStringContainsString('Fuer heute wurde bereits eine neue Stempelung begonnen.', $afterCraftedReject->text());

        // Verify yesterday's record remained untouched (still open Working, zero overlapping checkout recorded)
        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $yesterdayEntity = $timeRecordRepo->findById($yesterdayRecordId);
        self::assertNotNull($yesterdayEntity);
        self::assertSame(PunchSessionStatus::Working, $yesterdayEntity->getStatus());
        self::assertCount(1, $yesterdayEntity->getSegments());
        self::assertTrue($yesterdayEntity->getSegments()[0]->isOpen());
    }

    private function extractFormToken(Crawler $crawler, string $actionValue): string
    {
        $input = $crawler->filter(sprintf('input[name="action"][value="%s"]', $actionValue));
        self::assertGreaterThan(0, $input->count(), sprintf('Missing form with action=%s', $actionValue));
        $formNode = $input->ancestors()->filter('form')->first();
        $token = $formNode->filter('input[name="_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function findTableRowText(Crawler $crawler, string $dateLabel): string
    {
        foreach ($crawler->filter('table.timesheet-table tbody tr') as $row) {
            $text = preg_replace('/\s+/', ' ', trim($row->textContent)) ?? '';
            if (str_contains($text, $dateLabel)) {
                return $text;
            }
        }

        self::fail(sprintf('Could not find timesheet row for %s', $dateLabel));
    }

    private function countPdfPages(string $pdfBytes): int
    {
        preg_match_all('/\/Type\s*\/Page\b/', $pdfBytes, $matches);

        return count($matches[0]);
    }
}
