<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Reporting\Application\PersonalCalendar\CalendarDayClassifier;
use App\Reporting\Application\PersonalCalendar\CalendarDayStatus;
use App\Reporting\Application\Projection\ProjectedDay;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use PHPUnit\Framework\TestCase;

final class PersonalCalendarClassificationTest extends TestCase
{
    private CalendarDayClassifier $classifier;
    private AbsenceCodeCatalog $catalog;

    protected function setUp(): void
    {
        $this->classifier = new CalendarDayClassifier();
        $this->catalog = new AbsenceCodeCatalog();
    }

    public function testClassifiesSickWithHighestPriority(): void
    {
        $day = $this->makeProjectedDay(
            isoDate: '2026-06-10',
            rawDayNote: 'KA',
            expandedScheduleNote: 'Krank mit Attest',
            absenceCategory: AbsenceCategory::FullPaid,
            plannedBlock1: new ShiftBlockRecord(8, 0, 16, 0),
        );

        $result = $this->classifier->classify($day, 3, '2026-06-10', '2026-06-15', $this->catalog);

        self::assertSame(CalendarDayStatus::Sick, $result['status']);
        self::assertSame('Krank mit Attest', $result['label']);
        self::assertFalse($result['hasRemoteWork']);
    }

    public function testClassifiesVacationAzvRtAndBildungsurlaub(): void
    {
        foreach ([
            ['U', 'Urlaub'],
            ['AZV', 'AZV'],
            ['RT', 'Regenerationstag'],
            ['BU', 'Bildungsurlaub'],
        ] as [$code, $expectedLabel]) {
            $day = $this->makeProjectedDay(
                isoDate: '2026-06-11',
                rawDayNote: $code,
                expandedScheduleNote: $expectedLabel,
                absenceCategory: AbsenceCategory::FullPaid,
            );

            $result = $this->classifier->classify($day, 4, '2026-06-11', '2026-06-15', $this->catalog);

            self::assertSame(CalendarDayStatus::Vacation, $result['status']);
            self::assertSame($expectedLabel, $result['label']);
        }
    }

    public function testClassifiesOvertimeReductionAndApprovedBadgeFallback(): void
    {
        $day = $this->makeProjectedDay(
            isoDate: '2026-06-12',
            rawDayNote: 'UeS',
            expandedScheduleNote: 'UeS',
            absenceCategory: AbsenceCategory::UnpaidNoTargetReduction,
        );

        $result = $this->classifier->classify($day, 5, '2026-06-12', '2026-06-15', $this->catalog);
        self::assertSame(CalendarDayStatus::OvertimeReduction, $result['status']);
        self::assertSame('Gleittag', $result['label']);

        // Approved overtime reduction badge on unpublished future day
        $badge = new ApprovedAbsenceBadge(
            date: '2026-06-22',
            staffId: StaffId::fromString('019b3000-0000-7000-8000-000000000001'),
            category: ApprovedAbsenceBadge::CATEGORY_OVERTIME_REDUCTION,
            label: 'Mehrzeitabbau (22.06.)',
            rangeFrom: '2026-06-22',
            rangeTo: '2026-06-22',
        );
        $badgeResult = $this->classifier->classify(null, 1, '2026-06-22', '2026-06-15', $this->catalog, true, $badge);
        self::assertSame(CalendarDayStatus::OvertimeReduction, $badgeResult['status']);
    }

    public function testClassifiesWorkedRemoteAndWorkedOnSite(): void
    {
        $remoteDay = $this->makeProjectedDay(
            isoDate: '2026-06-08',
            trackedBlocks: [
                new ShiftBlockRecord(8, 0, 12, 0),
                new ShiftBlockRecord(13, 0, 16, 30),
            ],
            trackedBlockWorkLocations: [WorkLocation::OnSite->value, WorkLocation::Remote->value],
            hasRemoteWork: true,
            remoteWorkMinutes: 210,
        );

        $remoteResult = $this->classifier->classify($remoteDay, 1, '2026-06-08', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::WorkedRemote, $remoteResult['status']);
        self::assertTrue($remoteResult['hasRemoteWork']);

        $onSiteDay = $this->makeProjectedDay(
            isoDate: '2026-06-09',
            trackedBlocks: [new ShiftBlockRecord(7, 30, 15, 30)],
            trackedBlockWorkLocations: [WorkLocation::OnSite->value],
        );

        $onSiteResult = $this->classifier->classify($onSiteDay, 2, '2026-06-09', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::WorkedOnSite, $onSiteResult['status']);
        self::assertFalse($onSiteResult['hasRemoteWork']);
    }

    public function testClassifiesFlextimePlannedShiftPlannedFreeHolidayWeekendAndInactive(): void
    {
        $flexDay = $this->makeProjectedDay(
            isoDate: '2026-06-17',
            isFlextimeDay: true,
            flextimeLabel: 'IT',
            plannedDailyTargetNetMinutes: 480,
        );
        $flexResult = $this->classifier->classify($flexDay, 3, '2026-06-17', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::FlextimePlanned, $flexResult['status']);
        self::assertSame('Gleitzeit: IT', $flexResult['label']);

        $shiftDay = $this->makeProjectedDay(
            isoDate: '2026-06-18',
            plannedBlock1: new ShiftBlockRecord(8, 0, 16, 0),
            plannedDailyTargetNetMinutes: 480,
        );
        $shiftResult = $this->classifier->classify($shiftDay, 4, '2026-06-18', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::ShiftPlanned, $shiftResult['status']);

        $freeDay = $this->makeProjectedDay(
            isoDate: '2026-06-19',
            rawDayNote: 'Frei',
            expandedScheduleNote: 'Frei',
            absenceCategory: AbsenceCategory::NonWorkingDayTargetReduction,
        );
        $freeResult = $this->classifier->classify($freeDay, 5, '2026-06-19', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::PlannedFree, $freeResult['status']);

        $contractualFreeDay = $this->makeProjectedDay(
            isoDate: '2026-06-19',
            plannedDailyTargetNetMinutes: 0,
        );
        $contractualFreeResult = $this->classifier->classify($contractualFreeDay, 5, '2026-06-19', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::PlannedFree, $contractualFreeResult['status']);

        $holidayDay = $this->makeProjectedDay(
            isoDate: '2026-05-01',
            facilityDayNotice: 'Feiertag',
            isFlextimeDay: true,
            flextimeLabel: 'Homeoffice',
        );
        $holidayResult = $this->classifier->classify($holidayDay, 5, '2026-05-01', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::Holiday, $holidayResult['status']);
        self::assertSame('Feiertag', $holidayResult['label']);

        $weekendResult = $this->classifier->classify(null, 6, '2026-06-20', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::Weekend, $weekendResult['status']);

        $inactiveDay = $this->makeProjectedDay(
            isoDate: '2026-01-05',
            isActiveDay: false,
            inactiveReason: 'Vor Eintritt',
        );
        $inactiveResult = $this->classifier->classify($inactiveDay, 1, '2026-01-05', '2026-06-15', $this->catalog, true);
        self::assertSame(CalendarDayStatus::Inactive, $inactiveResult['status']);
        self::assertSame('Vor Eintritt', $inactiveResult['label']);
    }

    /**
     * @param list<ShiftBlockRecord> $trackedBlocks
     * @param list<string>           $trackedBlockWorkLocations
     */
    private function makeProjectedDay(
        string $isoDate,
        ?string $rawDayNote = null,
        ?string $facilityDayNotice = null,
        string $expandedScheduleNote = '',
        ?AbsenceCategory $absenceCategory = null,
        ?ShiftBlockRecord $plannedBlock1 = null,
        array $trackedBlocks = [],
        array $trackedBlockWorkLocations = [],
        bool $hasRemoteWork = false,
        int $remoteWorkMinutes = 0,
        bool $isFlextimeDay = false,
        ?string $flextimeLabel = null,
        bool $isActiveDay = true,
        ?string $inactiveReason = null,
        int $plannedDailyTargetNetMinutes = 480,
    ): ProjectedDay {
        $date = new \DateTimeImmutable($isoDate.' 00:00:00');

        return new ProjectedDay(
            date: $date,
            isoDate: $isoDate,
            isoYear: (int) $date->format('o'),
            weekNumber: (int) $date->format('W'),
            dayOfWeek: (int) $date->format('N'),
            block1: $trackedBlocks[0] ?? $plannedBlock1,
            block2: $trackedBlocks[1] ?? null,
            rawDayNote: $rawDayNote,
            facilityDayNotice: $facilityDayNotice,
            timesheetRemarkOverride: null,
            expandedScheduleNote: $expandedScheduleNote,
            resolvedTimesheetRemark: $expandedScheduleNote,
            breakMinutes: 30,
            weeklyHoursReference: 40.0,
            effectiveDailyTarget: Minutes::fromInt($plannedDailyTargetNetMinutes),
            workedTime: Minutes::zero(),
            netTime: Minutes::zero(),
            manualCorrectionTime: Minutes::zero(),
            dailyDelta: Minutes::zero(),
            absenceCategory: $absenceCategory,
            hasAnyEntry: $rawDayNote !== null || $plannedBlock1 !== null || $trackedBlocks !== [],
            trackedTimeUsed: $trackedBlocks !== [],
            hasRemoteWork: $hasRemoteWork,
            remoteWorkMinutes: $remoteWorkMinutes,
            plannedBlock1: $plannedBlock1,
            trackedBlocks: $trackedBlocks,
            trackedBlockWorkLocations: $trackedBlockWorkLocations,
            isFlextimeDay: $isFlextimeDay,
            flextimeLabel: $flextimeLabel,
            isActiveDay: $isActiveDay,
            inactiveReason: $inactiveReason,
            plannedDailyTargetNetMinutes: $plannedDailyTargetNetMinutes,
        );
    }
}
