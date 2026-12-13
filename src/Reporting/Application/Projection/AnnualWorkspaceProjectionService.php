<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounters;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\WeeklyBalanceCalculator;
use App\ShiftPlanning\Domain\WeeklyBalanceResult;
use App\ShiftPlanning\Domain\WeeklyCalculationInput;

final readonly class AnnualWorkspaceProjectionService
{
    public function __construct(
        private AbsenceCodeCatalog $catalog = new AbsenceCodeCatalog(),
        private WeeklyBalanceCalculator $weeklyCalculator = new WeeklyBalanceCalculator(),
    ) {
    }

    /**
     * @param list<FacilityAreaSummary>|null $areasOverride
     */
    public function project(
        WorkspaceSnapshot $snapshot,
        ?array $areasOverride = null,
    ): WorkspaceAnnualProjection {
        $planningYear = $snapshot->planningYear;
        $weeksInYear = IsoWeek::weeksInYear($planningYear);
        $breakMode = $this->resolveBreakMode($snapshot->breakCalculationSetting);

        $areas = $areasOverride ?? $snapshot->areas;
        /** @var array<string, FacilityAreaSummary> $areasById */
        $areasById = [];
        foreach ($areas as $area) {
            $areasById[$area->id->toString()] = $area;
        }

        /** @var array<int, WeekScheduleRecord> $weeksByNumber */
        $weeksByNumber = [];
        foreach ($snapshot->weeks as $weekRecord) {
            $weeksByNumber[$weekRecord->weekNumber] = $weekRecord;
        }

        /** @var array<string, EmployeeAnnualProjection> $employeesByStaffId */
        $employeesByStaffId = [];

        foreach ($snapshot->staffMembers as $staff) {
            $areaName = $staff->areaId !== null
                ? ($areasById[$staff->areaId->toString()]->name ?? null)
                : null;

            $employeesByStaffId[$staff->id->toString()] = $this->projectEmployee(
                staff: $staff,
                areaName: $areaName,
                planningYear: $planningYear,
                weeksInYear: $weeksInYear,
                weeksByNumber: $weeksByNumber,
                breakMode: $breakMode,
            );
        }

        return new WorkspaceAnnualProjection(
            planningYear: $planningYear,
            weeksInYear: $weeksInYear,
            employeesByStaffId: $employeesByStaffId,
            areasById: $areasById,
        );
    }

    public function resolveTimesheetRemark(
        ?string $dayNote,
        ?string $facilityDayNotice,
        ?string $override,
    ): string {
        if ($override !== null) {
            $trimmedOverride = trim($override);
            if ($trimmedOverride !== '') {
                if (strtolower($trimmedOverride) === 'x') {
                    return '';
                }

                return $trimmedOverride;
            }
        }

        $baseNote = ($dayNote !== null && trim($dayNote) !== '')
            ? $dayNote
            : $facilityDayNotice;

        return $this->catalog->expandLabel($baseNote);
    }

    /**
     * @param array<int, WeekScheduleRecord> $weeksByNumber
     */
    private function projectEmployee(
        StaffMemberRecord $staff,
        ?string $areaName,
        int $planningYear,
        int $weeksInYear,
        array $weeksByNumber,
        BreakCalculationMode $breakMode,
    ): EmployeeAnnualProjection {
        $startOvertimeBalance = Minutes::fromInt($staff->overtimeCarryoverMinutes);
        $startAccounts = new RollingAccounts(
            vacationDays: round($staff->annualLeaveDays + $staff->carryoverLeaveDays, 2),
            azvDays: round($staff->azvDays, 2),
            regenerationDays: round($staff->regenerationDays, 2),
        );

        $runningOvertime = $startOvertimeBalance;
        $runningAccounts = $startAccounts;
        $runningCounters = new AnnualCounters();

        $totalTargetMinutes = 0;
        $totalNetMinutes = 0;

        /** @var array<int, WeeklyBalanceResult> $weeklyResults */
        $weeklyResults = [];
        /** @var array<string, ProjectedDay> $daysByIsoDate */
        $daysByIsoDate = [];

        $staffIdString = $staff->id->toString();

        for ($weekNumber = 1; $weekNumber <= $weeksInYear; ++$weekNumber) {
            $isoWeek = new IsoWeek($planningYear, $weekNumber);
            $weekRecord = $weeksByNumber[$weekNumber] ?? null;
            $employeeRow = $this->findEmployeeWeekRow($weekRecord, $staffIdString);
            $facilityNotices = $weekRecord !== null ? $weekRecord->facilityDayNotices : [];

            /** @var list<DailyShiftEntry> $domainDays */
            $domainDays = [];
            /** @var array<int, ?DayEntryRecord> $dayRecords */
            $dayRecords = [];

            for ($day = 1; $day <= 5; ++$day) {
                $dayRecord = $employeeRow?->days[$day] ?? null;
                $dayRecords[$day] = $dayRecord;
                $facilityNotice = $facilityNotices[$day] ?? null;
                $domainDays[] = $this->toDailyShiftEntry($dayRecord, $facilityNotice);
            }

            $baseWorkdays = ($employeeRow !== null && $employeeRow->weeklyWorkDaysOverride !== null)
                ? $employeeRow->weeklyWorkDaysOverride
                : $staff->weeklyWorkDays;

            $weekResult = $this->weeklyCalculator->calculate(new WeeklyCalculationInput(
                baseWorkdays: $baseWorkdays,
                contractWeeklyHours: $staff->weeklyHours,
                days: $domainDays,
                isYouth: $staff->isMinor,
                breakMode: $breakMode,
                previousOvertimeBalance: $runningOvertime,
                previousAccounts: $runningAccounts,
                previousCounters: $runningCounters,
            ));

            $runningOvertime = $weekResult->newOvertimeBalance;
            $runningAccounts = $weekResult->accounts;
            $runningCounters = $weekResult->annualCounters;
            $totalTargetMinutes += $weekResult->weeklyTarget->toInt();
            $totalNetMinutes += $weekResult->weeklyActual->toInt();
            $weeklyResults[$weekNumber] = $weekResult;

            for ($day = 1; $day <= 5; ++$day) {
                $index = $day - 1;
                $date = $isoWeek->weekday($day);
                $isoDate = $date->format('Y-m-d');
                $dayRecord = $dayRecords[$day];
                $domainDay = $domainDays[$index];
                $dayResult = $weekResult->dailyResults[$index];
                $rawDailyTarget = $weekResult->dailyTargets[$index];
                $facilityNotice = $facilityNotices[$day] ?? null;

                $hasAnyEntry = $domainDay->hasAnyEntry($this->catalog);
                $isTargetReduction = $dayResult->absenceCategory === AbsenceCategory::NonWorkingDayTargetReduction;

                $effectiveDailyTarget = (!$hasAnyEntry || $isTargetReduction || $weekResult->isEmptyWeek)
                    ? Minutes::zero()
                    : $rawDailyTarget;

                $dailyDelta = $dayResult->netTime->subtract($effectiveDailyTarget);
                $weeklyHoursReference = ($dayRecord !== null && $dayRecord->weeklyHoursOverride !== null)
                    ? $dayRecord->weeklyHoursOverride
                    : $staff->weeklyHours;

                $rawNote = $dayRecord?->dayNote;
                $expandedScheduleNote = $this->catalog->expandLabel($rawNote ?? $facilityNotice);
                $resolvedTimesheetRemark = $this->resolveTimesheetRemark(
                    dayNote: $rawNote,
                    facilityDayNotice: $facilityNotice,
                    override: $dayRecord?->timesheetRemarkOverride,
                );

                $daysByIsoDate[$isoDate] = new ProjectedDay(
                    date: $date,
                    isoDate: $isoDate,
                    isoYear: $planningYear,
                    weekNumber: $weekNumber,
                    dayOfWeek: $day,
                    block1: $dayRecord?->block1,
                    block2: $dayRecord?->block2,
                    rawDayNote: $rawNote,
                    facilityDayNotice: $facilityNotice,
                    timesheetRemarkOverride: $dayRecord?->timesheetRemarkOverride,
                    expandedScheduleNote: $expandedScheduleNote,
                    resolvedTimesheetRemark: $resolvedTimesheetRemark,
                    breakMinutes: $dayResult->breakTime->toInt(),
                    weeklyHoursReference: $weeklyHoursReference,
                    effectiveDailyTarget: $effectiveDailyTarget,
                    workedTime: $dayResult->workedTime,
                    netTime: $dayResult->netTime,
                    manualCorrectionTime: $dayResult->manualCorrectionTime,
                    dailyDelta: $dailyDelta,
                    absenceCategory: $dayResult->absenceCategory,
                    hasAnyEntry: $hasAnyEntry,
                );
            }
        }

        ksort($daysByIsoDate);

        return new EmployeeAnnualProjection(
            staff: $staff,
            areaName: $areaName,
            daysByIsoDate: $daysByIsoDate,
            weeklyResults: $weeklyResults,
            totalTargetTime: Minutes::fromInt($totalTargetMinutes),
            totalNetTime: Minutes::fromInt($totalNetMinutes),
            startOvertimeBalance: $startOvertimeBalance,
            endOvertimeBalance: $runningOvertime,
            startAccounts: $startAccounts,
            endAccounts: $runningAccounts,
            annualCounters: $runningCounters,
        );
    }

    private function findEmployeeWeekRow(?WeekScheduleRecord $weekRecord, string $staffIdString): ?EmployeeWeekRecord
    {
        if ($weekRecord === null) {
            return null;
        }

        foreach ($weekRecord->employeeRows as $row) {
            if ($row->staffId->toString() === $staffIdString) {
                return $row;
            }
        }

        return null;
    }

    private function toDailyShiftEntry(?DayEntryRecord $record, ?string $facilityDayNotice): DailyShiftEntry
    {
        if ($record === null) {
            return new DailyShiftEntry(facilityDayInfo: $facilityDayNotice);
        }

        return new DailyShiftEntry(
            firstBlock: $this->toTimeRange($record->block1),
            secondBlock: $this->toTimeRange($record->block2),
            note: $record->dayNote,
            facilityDayInfo: $facilityDayNotice,
            manualBreakCorrection: Minutes::fromInt($record->manualBreakCorrectionMinutes),
            manualOvertimeCorrectionDecimalHours: $record->manualOvertimeCorrectionDecimal,
            manualOvertimeCorrectionTime: Minutes::fromInt($record->manualOvertimeCorrectionMinutes),
            overrideWeeklyTargetHours: $record->weeklyHoursOverride,
        );
    }

    private function toTimeRange(?ShiftBlockRecord $block): ?TimeRange
    {
        if ($block === null) {
            return null;
        }

        return new TimeRange(
            new TimeOfDay($block->startHour, $block->startMinute),
            new TimeOfDay($block->endHour, $block->endMinute),
        );
    }

    private function resolveBreakMode(BreakCalculationSetting $setting): BreakCalculationMode
    {
        return match ($setting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };
    }
}
