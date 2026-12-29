<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

final class Phase29BParityFunctionalTest extends DatabaseWebTestCase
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

    public function testWeeklyScheduleAbsenceHubAndTimeOnlyDashboardParityEndToEnd(): void
    {
        $this->client->disableReboot();

        $berlin = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('2026-06-15 16:30:00', $berlin);
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow($now);

        $facility = $this->createFacility(name: 'Kita 29B Paritaet', planningYear: 2026);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Elementar'));

        $rosterStaffId = StaffId::fromString('019529bf-0000-7000-8000-000000000101');
        $timeOnlyStaffId = StaffId::fromString('019529bf-0000-7000-8000-000000000102');
        $isoWeek = IsoWeek::fromDate(new \DateTimeImmutable('2026-06-15', $berlin));

        $credit = new OvertimeCreditRecord(
            id: '019529bf-0000-7000-8000-00000000c001',
            facilityId: $facility->getIdString(),
            staffId: $rosterStaffId->toString(),
            creditDate: '2026-06-15',
            minutes: 90,
            reasonPreset: 'Sonderarbeit',
            reason: 'Elternabend Vorbereitung',
            grantedByUserId: '019529bf-0000-7000-8000-000000000901',
            grantedByName: 'Leitung 29B',
            grantedAt: new \DateTimeImmutable('2026-06-15 10:00:00', new \DateTimeZone('UTC')),
        );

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
                new StaffMemberRecord(
                    id: $rosterStaffId,
                    displayName: 'Ralf Roster',
                    personnelNumber: 'PN-29B1',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 28.0,
                    carryoverLeaveDays: 2.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                    additionalLeaveDays: 2.0,
                ),
                new StaffMemberRecord(
                    id: $timeOnlyStaffId,
                    displayName: 'Tina TimeOnly',
                    personnelNumber: 'PN-29B2',
                    areaId: $area->getId(),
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
                    isScheduledInRoster: false,
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $rosterStaffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
                            ],
                        ),
                    ],
                ),
            ],
            overtimeCredits: [$credit],
        ));

        $leitung = $this->createUser(
            email: 'leitung-29b@example.test',
            displayName: 'Leitung 29B',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $rosterEmployee = $this->createUser(
            email: 'ralf-29b@example.test',
            displayName: 'Ralf Roster',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $rosterStaffId,
        );
        $timeOnlyEmployee = $this->createUser(
            email: 'tina-29b@example.test',
            displayName: 'Tina TimeOnly',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $timeOnlyStaffId,
        );

        // Enable time tracking in settings
        $this->loginUserWithMfa($leitung);
        $settingsCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/settings');
        self::assertResponseIsSuccessful();
        $settingsToken = $settingsCrawler->filter('form[action$="/settings"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/settings', [
            '_token' => $settingsToken,
            'name' => $facility->getName(),
            'type' => $facility->getType(),
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'time_tracking_enabled' => '1',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/settings');

        // Seed checked-out tracked punches on 2026-06-15:
        // - Ralf Roster punched 08:00-17:30 with 30m break -> 540m net (+60m overtime vs 480m planned; +90m credit -> +02:30 total!)
        // - Tina TimeOnly punched 08:00-16:30 with 30m break -> 480m net (vs 480m contract target -> 00:00 delta!)
        $trackedCalc = new TrackedWorkTimeCalculator();
        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $workDate = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));

        $rosterSegs = [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $berlin), new \DateTimeImmutable('2026-06-15 17:30:00', $berlin))];
        $rosterBreaks = [new TimeInterval(new \DateTimeImmutable('2026-06-15 12:00:00', $berlin), new \DateTimeImmutable('2026-06-15 12:30:00', $berlin))];
        $rosterRecord = new TimeRecordEntity('019529bf-0000-7000-8000-00000000r001', $facility->getId(), $rosterStaffId, $workDate, $now);
        $rosterRecord->applyPunchTransition(
            newState: new PunchState(PunchSessionStatus::CheckedOut, $rosterSegs, $rosterBreaks),
            calculation: $trackedCalc->calculate($rosterSegs, $rosterBreaks, false, BreakCalculationMode::MinuteExact),
            now: $now,
        );
        $timeRecordRepo->save($rosterRecord);

        $timeOnlySegs = [new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $berlin), new \DateTimeImmutable('2026-06-15 16:30:00', $berlin))];
        $timeOnlyBreaks = [new TimeInterval(new \DateTimeImmutable('2026-06-15 12:00:00', $berlin), new \DateTimeImmutable('2026-06-15 12:30:00', $berlin))];
        $timeOnlyRecord = new TimeRecordEntity('019529bf-0000-7000-8000-00000000r002', $facility->getId(), $timeOnlyStaffId, $workDate, $now);
        $timeOnlyRecord->applyPunchTransition(
            newState: new PunchState(PunchSessionStatus::CheckedOut, $timeOnlySegs, $timeOnlyBreaks),
            calculation: $trackedCalc->calculate($timeOnlySegs, $timeOnlyBreaks, false, BreakCalculationMode::MinuteExact),
            now: $now,
        );
        $timeRecordRepo->save($timeOnlyRecord);

        // 1) S2-03: Weekly Schedule Matrix renders tracked-time Ist (41:00) & Saldo (+02:30 incl. +01:30 credit)
        $this->loginUserWithMfa($leitung);
        $scheduleCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/%d?detail=4', $facility->getIdString(), $isoWeek->week));
        self::assertResponseIsSuccessful();
        $scheduleText = $scheduleCrawler->text();
        self::assertStringContainsString('41:00', $scheduleText);
        self::assertStringContainsString('+02:30', $scheduleText);

        // 2) S2-12: Absence Requests Hub renders full parity balances (32 leave days incl. +2 additionalLeaveDays, +02:30 overtime incl. credit + tracked punch)
        $this->loginUserWithMfa($rosterEmployee);
        $hubCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests');
        self::assertResponseIsSuccessful();
        $hubText = $hubCrawler->text();
        self::assertStringContainsString('32', $hubText);
        self::assertStringContainsString('+02:30', $hubText);

        // 3) S2-17: Clock Dashboard for Time-Only non-flextime employee shows "Tages-Soll (Vertrag): 08:00" and NOT "+08:00" phantom overtime
        $this->loginUserWithMfa($timeOnlyEmployee);
        $clockCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        $clockText = $clockCrawler->text();
        self::assertStringContainsString('Tages-Soll (Vertrag): 08:00', $clockText);
        self::assertStringNotContainsString('+08:00', $clockText);
    }
}
