<?php

declare(strict_types=1);

namespace App\Automation\Domain;

use App\Automation\Domain\AutoSchedule\RollingRosterResolver;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\RecurringPatternRecord;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekTemplateRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class ScheduleApplicationEngine
{
    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
    ];

    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private RollingRosterResolver $rollingRosterResolver = new RollingRosterResolver(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
    ) {
    }

    /**
     * @param list<AreaId>                               $allowedAreaIds             Empty list means unrestricted facility-wide scope
     * @param array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff
     */
    public function applyWeekTemplate(
        WorkspaceSnapshot $snapshot,
        WeekTemplateRecord $template,
        int $fromWeek,
        int $toWeek,
        ApplyConflictMode $conflictMode = ApplyConflictMode::PreserveAbsencesAndExisting,
        array $allowedAreaIds = [],
        array $outgoingSecondmentsByStaff = [],
    ): AutomationApplyResult {
        $this->assertValidWeekRange($snapshot->planningYear, $fromWeek, $toWeek);

        $activeStaffById = $this->indexActiveStaff($snapshot->staffMembers);
        $weeksByNumber = $this->indexWeeks($snapshot->weeks);

        $appliedDays = 0;
        $skippedAbsenceDays = 0;
        $skippedHolidayDays = 0;
        $skippedExistingDays = 0;
        $skippedOutOfScopeRows = 0;
        $warnings = [];

        for ($weekNumber = $fromWeek; $weekNumber <= $toWeek; ++$weekNumber) {
            $isoWeek = new IsoWeek($snapshot->planningYear, $weekNumber);
            $week = $weeksByNumber[$weekNumber] ?? new WeekScheduleRecord($weekNumber);
            $rowsByStaff = $this->indexRows($week->employeeRows);

            foreach ($template->rows as $templateRow) {
                $staffKey = $templateRow->staffId->toString();
                $staff = $activeStaffById[$staffKey] ?? null;
                if ($staff === null) {
                    continue;
                }

                if (!$this->isStaffInScope($staff, $allowedAreaIds)) {
                    ++$skippedOutOfScopeRows;
                    continue;
                }

                $existingRow = $rowsByStaff[$staffKey] ?? null;
                $updatedDays = $existingRow !== null ? $existingRow->days : [];
                $rowChanged = false;

                foreach ($templateRow->days as $dayOfWeek => $templateDay) {
                    // Weekly templates stay strictly Monday-Friday; Saturday/Sunday remain manual.
                    if ($dayOfWeek < 1 || $dayOfWeek > 5) {
                        continue;
                    }

                    $dayDate = $isoWeek->weekday($dayOfWeek);
                    if (!$this->isStaffEligibleOnDate($staff, $dayDate, $outgoingSecondmentsByStaff[$staffKey] ?? [])) {
                        continue;
                    }

                    if ($this->absenceCatalog->isFacilityFreeDay($week->facilityDayNotices[$dayOfWeek] ?? null)) {
                        ++$skippedHolidayDays;
                        continue;
                    }

                    $existingDay = $updatedDays[$dayOfWeek] ?? null;
                    if ($this->isProtectedAbsence($existingDay)) {
                        ++$skippedAbsenceDays;
                        continue;
                    }

                    if ($existingDay !== null && $existingDay->planningState === PlanningCellState::Pinned) {
                        ++$skippedExistingDays;
                        continue;
                    }

                    if ($conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting && $this->hasExistingShift($existingDay)) {
                        ++$skippedExistingDays;
                        continue;
                    }

                    $updatedDays[$dayOfWeek] = new DayEntryRecord(
                        dayOfWeek: $dayOfWeek,
                        block1: $templateDay->block1,
                        block2: $templateDay->block2,
                        dayNote: $templateDay->dayNote,
                        manualBreakCorrectionMinutes: $templateDay->manualBreakCorrectionMinutes,
                        manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal ?? 0.0,
                        manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes ?? 0,
                        weeklyHoursOverride: $templateDay->weeklyHoursOverride,
                        timesheetRemarkOverride: $existingDay?->timesheetRemarkOverride,
                        actualBlock1: $existingDay?->actualBlock1,
                        actualBlock2: $existingDay?->actualBlock2,
                        actualBreakCorrectionMinutes: $existingDay?->actualBreakCorrectionMinutes,
                        actualCorrectionReason: $existingDay?->actualCorrectionReason,
                        actualRecordedByDisplayName: $existingDay?->actualRecordedByDisplayName,
                        dayEvents: ($existingDay !== null && $existingDay->dayEvents !== []) ? $existingDay->dayEvents : $templateDay->dayEvents,
                        additionalBlocks: $templateDay->additionalBlocks,
                        actualAdditionalBlocks: $existingDay->actualAdditionalBlocks ?? [],
                        employeeTimesheetNote: $existingDay?->employeeTimesheetNote,
                    );
                    ++$appliedDays;
                    $rowChanged = true;
                }

                if ($rowChanged) {
                    $rowsByStaff[$staffKey] = new EmployeeWeekRecord(
                        staffId: $staff->id,
                        days: $updatedDays,
                        weeklyWorkDaysOverride: $existingRow->weeklyWorkDaysOverride ?? $templateRow->weeklyWorkDaysOverride,
                        extraRowVisible: $existingRow->extraRowVisible ?? $templateRow->extraRowVisible,
                    );
                }
            }

            if ($week->facilityDayNotices !== [] || $rowsByStaff !== [] || $week->isPublished()) {
                $weeksByNumber[$weekNumber] = $week->withDraftContent(
                    facilityDayNotices: $week->facilityDayNotices,
                    employeeRows: array_values($rowsByStaff),
                );
            }
        }

        return new AutomationApplyResult(
            snapshot: $snapshot->withWeeks(array_values($weeksByNumber)),
            summary: new AutomationApplySummary(
                appliedDays: $appliedDays,
                skippedAbsenceDays: $skippedAbsenceDays,
                skippedHolidayDays: $skippedHolidayDays,
                skippedExistingDays: $skippedExistingDays,
                skippedOutOfScopeRows: $skippedOutOfScopeRows,
                warnings: $warnings,
            ),
        );
    }

    /**
     * @param list<RecurringPatternRecord>               $patterns
     * @param list<AreaId>                               $allowedAreaIds
     * @param array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff
     */
    public function applyRecurringPatterns(
        WorkspaceSnapshot $snapshot,
        array $patterns,
        int $fromWeek,
        int $toWeek,
        ApplyConflictMode $conflictMode = ApplyConflictMode::PreserveAbsencesAndExisting,
        array $allowedAreaIds = [],
        array $outgoingSecondmentsByStaff = [],
    ): AutomationApplyResult {
        $this->assertValidWeekRange($snapshot->planningYear, $fromWeek, $toWeek);

        $activeStaffById = $this->indexActiveStaff($snapshot->staffMembers);
        $weeksByNumber = $this->indexWeeks($snapshot->weeks);

        $appliedDays = 0;
        $skippedAbsenceDays = 0;
        $skippedHolidayDays = 0;
        $skippedExistingDays = 0;
        $skippedOutOfScopeRows = 0;
        $warnings = [];

        $activePatterns = array_values(array_filter(
            $patterns,
            static fn (RecurringPatternRecord $pattern): bool => $pattern->isActive,
        ));

        for ($weekNumber = $fromWeek; $weekNumber <= $toWeek; ++$weekNumber) {
            $isoWeek = new IsoWeek($snapshot->planningYear, $weekNumber);
            $week = $weeksByNumber[$weekNumber] ?? new WeekScheduleRecord($weekNumber);
            $rowsByStaff = $this->indexRows($week->employeeRows);

            foreach ($activePatterns as $pattern) {
                $staffKey = $pattern->staffId->toString();
                $staff = $activeStaffById[$staffKey] ?? null;
                if ($staff === null) {
                    continue;
                }

                if (!$this->isStaffInScope($staff, $allowedAreaIds)) {
                    ++$skippedOutOfScopeRows;
                    continue;
                }

                $existingRow = $rowsByStaff[$staffKey] ?? null;
                $updatedDays = $existingRow !== null ? $existingRow->days : [];
                $rowChanged = false;

                foreach ($pattern->days as $dayOfWeek => $patternDay) {
                    // Recurring patterns stay strictly Monday-Friday; Saturday/Sunday remain manual.
                    if ($dayOfWeek < 1 || $dayOfWeek > 5) {
                        continue;
                    }

                    $dayDate = $isoWeek->weekday($dayOfWeek);
                    if (!$this->isStaffEligibleOnDate($staff, $dayDate, $outgoingSecondmentsByStaff[$staffKey] ?? [])) {
                        continue;
                    }

                    if ($this->absenceCatalog->isFacilityFreeDay($week->facilityDayNotices[$dayOfWeek] ?? null)) {
                        ++$skippedHolidayDays;
                        continue;
                    }

                    $existingDay = $updatedDays[$dayOfWeek] ?? null;
                    if ($this->isProtectedAbsence($existingDay)) {
                        ++$skippedAbsenceDays;
                        continue;
                    }

                    if ($existingDay !== null && $existingDay->planningState === PlanningCellState::Pinned) {
                        ++$skippedExistingDays;
                        continue;
                    }

                    if ($conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting && $this->hasExistingShift($existingDay)) {
                        ++$skippedExistingDays;
                        continue;
                    }

                    $updatedDays[$dayOfWeek] = new DayEntryRecord(
                        dayOfWeek: $dayOfWeek,
                        block1: $patternDay->block1,
                        block2: $patternDay->block2,
                        dayNote: $patternDay->dayNote,
                        manualBreakCorrectionMinutes: $patternDay->manualBreakCorrectionMinutes,
                        manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal ?? 0.0,
                        manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes ?? 0,
                        weeklyHoursOverride: $patternDay->weeklyHoursOverride,
                        timesheetRemarkOverride: $existingDay?->timesheetRemarkOverride,
                        actualBlock1: $existingDay?->actualBlock1,
                        actualBlock2: $existingDay?->actualBlock2,
                        actualBreakCorrectionMinutes: $existingDay?->actualBreakCorrectionMinutes,
                        actualCorrectionReason: $existingDay?->actualCorrectionReason,
                        actualRecordedByDisplayName: $existingDay?->actualRecordedByDisplayName,
                        dayEvents: ($existingDay !== null && $existingDay->dayEvents !== []) ? $existingDay->dayEvents : $patternDay->dayEvents,
                        additionalBlocks: $patternDay->additionalBlocks,
                        actualAdditionalBlocks: $existingDay->actualAdditionalBlocks ?? [],
                        employeeTimesheetNote: $existingDay?->employeeTimesheetNote,
                    );
                    ++$appliedDays;
                    $rowChanged = true;
                }

                if ($rowChanged) {
                    $rowsByStaff[$staffKey] = new EmployeeWeekRecord(
                        staffId: $staff->id,
                        days: $updatedDays,
                        weeklyWorkDaysOverride: $existingRow?->weeklyWorkDaysOverride,
                        extraRowVisible: $existingRow->extraRowVisible ?? false,
                    );
                }
            }

            if ($week->facilityDayNotices !== [] || $rowsByStaff !== [] || $week->isPublished()) {
                $weeksByNumber[$weekNumber] = $week->withDraftContent(
                    facilityDayNotices: $week->facilityDayNotices,
                    employeeRows: array_values($rowsByStaff),
                );
            }
        }

        return new AutomationApplyResult(
            snapshot: $snapshot->withWeeks(array_values($weeksByNumber)),
            summary: new AutomationApplySummary(
                appliedDays: $appliedDays,
                skippedAbsenceDays: $skippedAbsenceDays,
                skippedHolidayDays: $skippedHolidayDays,
                skippedExistingDays: $skippedExistingDays,
                skippedOutOfScopeRows: $skippedOutOfScopeRows,
                warnings: $warnings,
            ),
        );
    }

    /**
     * @param list<AreaId>                               $allowedAreaIds
     * @param array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff
     */
    public function applyRollingRotation(
        WorkspaceSnapshot $snapshot,
        RollingRotationRecord $rotation,
        int $fromWeek,
        int $toWeek,
        ApplyConflictMode $conflictMode = ApplyConflictMode::PreserveAbsencesAndExisting,
        array $allowedAreaIds = [],
        array $outgoingSecondmentsByStaff = [],
    ): AutomationApplyResult {
        $this->assertValidWeekRange($snapshot->planningYear, $fromWeek, $toWeek);

        $activeStaffById = $this->indexActiveStaff($snapshot->staffMembers);
        $weeksByNumber = $this->indexWeeks($snapshot->weeks);

        $appliedDays = 0;
        $skippedAbsenceDays = 0;
        $skippedHolidayDays = 0;
        $skippedExistingDays = 0;
        $skippedOutOfScopeRows = 0;
        $warnings = [];

        $rotationBlock = new ShiftBlockRecord(
            startHour: $rotation->startHour,
            startMinute: $rotation->startMinute,
            endHour: $rotation->endHour,
            endMinute: $rotation->endMinute,
        );
        $rotationNote = $rotation->dayNote !== '' ? $rotation->dayNote : null;

        for ($weekNumber = $fromWeek; $weekNumber <= $toWeek; ++$weekNumber) {
            $isoWeek = new IsoWeek($snapshot->planningYear, $weekNumber);
            $assignedStaffId = $this->resolveParticipantForWeek($rotation, $weekNumber, $snapshot->planningYear);
            $staffKey = $assignedStaffId->toString();
            $staff = $activeStaffById[$staffKey] ?? null;

            if ($staff === null) {
                $warnings[] = sprintf('KW %d: Zugewiesener Mitarbeitender (%s) ist nicht aktiv - bitte Rotation pruefen.', $weekNumber, $staffKey);
                continue;
            }

            if (!$this->isStaffInScope($staff, $allowedAreaIds)) {
                ++$skippedOutOfScopeRows;
                continue;
            }

            $week = $weeksByNumber[$weekNumber] ?? new WeekScheduleRecord($weekNumber);
            $rowsByStaff = $this->indexRows($week->employeeRows);
            $existingRow = $rowsByStaff[$staffKey] ?? null;
            $updatedDays = $existingRow !== null ? $existingRow->days : [];
            $rowChanged = false;

            foreach ($rotation->weekdays as $dayOfWeek) {
                $dayDate = $isoWeek->weekday($dayOfWeek);
                if (!$this->isStaffEligibleOnDate($staff, $dayDate, $outgoingSecondmentsByStaff[$staffKey] ?? [])) {
                    continue;
                }

                if ($this->absenceCatalog->isFacilityFreeDay($week->facilityDayNotices[$dayOfWeek] ?? null)) {
                    ++$skippedHolidayDays;
                    continue;
                }

                $existingDay = $updatedDays[$dayOfWeek] ?? null;
                if ($this->isProtectedAbsence($existingDay)) {
                    ++$skippedAbsenceDays;
                    $warnings[] = sprintf(
                        'KW %d %s: %s abwesend (%s) - bitte Vertretung waehlen',
                        $weekNumber,
                        self::WEEKDAY_LABELS[$dayOfWeek],
                        $staff->displayName,
                        $existingDay->dayNote ?? 'Abwesend',
                    );
                    continue;
                }

                if ($existingDay !== null && $existingDay->planningState === PlanningCellState::Pinned) {
                    ++$skippedExistingDays;
                    continue;
                }

                if ($conflictMode === ApplyConflictMode::PreserveAbsencesAndExisting && $this->hasExistingShift($existingDay)) {
                    ++$skippedExistingDays;
                    continue;
                }

                $updatedDays[$dayOfWeek] = new DayEntryRecord(
                    dayOfWeek: $dayOfWeek,
                    block1: $rotationBlock,
                    block2: null,
                    dayNote: $rotationNote,
                    manualBreakCorrectionMinutes: $existingDay->manualBreakCorrectionMinutes ?? 0,
                    manualOvertimeCorrectionDecimal: $existingDay->manualOvertimeCorrectionDecimal ?? 0.0,
                    manualOvertimeCorrectionMinutes: $existingDay->manualOvertimeCorrectionMinutes ?? 0,
                    weeklyHoursOverride: $existingDay?->weeklyHoursOverride,
                    timesheetRemarkOverride: $existingDay?->timesheetRemarkOverride,
                    actualBlock1: $existingDay?->actualBlock1,
                    actualBlock2: $existingDay?->actualBlock2,
                    actualBreakCorrectionMinutes: $existingDay?->actualBreakCorrectionMinutes,
                    actualCorrectionReason: $existingDay?->actualCorrectionReason,
                    actualRecordedByDisplayName: $existingDay?->actualRecordedByDisplayName,
                    dayEvents: $existingDay->dayEvents ?? [],
                    additionalBlocks: [],
                    actualAdditionalBlocks: $existingDay->actualAdditionalBlocks ?? [],
                    employeeTimesheetNote: $existingDay?->employeeTimesheetNote,
                );
                ++$appliedDays;
                $rowChanged = true;
            }

            if ($rowChanged) {
                $rowsByStaff[$staffKey] = new EmployeeWeekRecord(
                    staffId: $staff->id,
                    days: $updatedDays,
                    weeklyWorkDaysOverride: $existingRow?->weeklyWorkDaysOverride,
                    extraRowVisible: $existingRow->extraRowVisible ?? false,
                );

                $weeksByNumber[$weekNumber] = $week->withDraftContent(
                    facilityDayNotices: $week->facilityDayNotices,
                    employeeRows: array_values($rowsByStaff),
                );
            }
        }

        return new AutomationApplyResult(
            snapshot: $snapshot->withWeeks(array_values($weeksByNumber)),
            summary: new AutomationApplySummary(
                appliedDays: $appliedDays,
                skippedAbsenceDays: $skippedAbsenceDays,
                skippedHolidayDays: $skippedHolidayDays,
                skippedExistingDays: $skippedExistingDays,
                skippedOutOfScopeRows: $skippedOutOfScopeRows,
                warnings: $warnings,
            ),
        );
    }

    public function resolveParticipantForWeek(RollingRotationRecord $rotation, int $weekNumber, ?int $planningYear = null): StaffId
    {
        $resolvedYear = $planningYear ?? ($rotation->anchorYear > 0 ? $rotation->anchorYear : 2026);
        $maxWeek = IsoWeek::weeksInYear($resolvedYear);

        return $this->rollingRosterResolver->resolvePrimaryStaffId(
            track: $rotation,
            targetWeek: new IsoWeek($resolvedYear, min($weekNumber, $maxWeek)),
            fallbackAnchorYear: $resolvedYear,
        );
    }

    /**
     * @return array<int, StaffId>
     */
    public function previewRollingRotation(RollingRotationRecord $rotation, int $fromWeek, int $toWeek, ?int $planningYear = null): array
    {
        $assignments = [];
        for ($week = $fromWeek; $week <= $toWeek; ++$week) {
            $assignments[$week] = $this->resolveParticipantForWeek($rotation, $week, $planningYear);
        }

        return $assignments;
    }

    private function assertValidWeekRange(int $planningYear, int $fromWeek, int $toWeek): void
    {
        $maxWeeks = IsoWeek::weeksInYear($planningYear);
        if ($fromWeek < 1 || $toWeek < 1 || $fromWeek > $maxWeeks || $toWeek > $maxWeeks) {
            throw new \InvalidArgumentException(sprintf('Kalenderwochen muessen zwischen 1 und %d liegen.', $maxWeeks));
        }

        if ($fromWeek > $toWeek) {
            throw new \InvalidArgumentException('Start-Kalenderwoche darf nicht nach der End-Kalenderwoche liegen.');
        }
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     *
     * @return array<string, StaffMemberRecord>
     */
    private function indexActiveStaff(array $staffMembers): array
    {
        $indexed = [];
        foreach ($staffMembers as $staff) {
            if ($staff->isActive && $staff->isScheduledInRoster) {
                $indexed[$staff->id->toString()] = $staff;
            }
        }

        return $indexed;
    }

    /**
     * @param list<StaffSecondmentRecord> $outgoingSecondments
     */
    private function isStaffEligibleOnDate(
        StaffMemberRecord $staff,
        \DateTimeImmutable $dayDate,
        array $outgoingSecondments,
    ): bool {
        if (!$this->employmentResolver->isEmployedAndActiveOnDate($staff, $dayDate)) {
            return false;
        }

        if ($outgoingSecondments !== []) {
            $dateIso = $dayDate->format('Y-m-d');
            foreach ($outgoingSecondments as $secondment) {
                if ($secondment->coversDate($dateIso)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<WeekScheduleRecord> $weeks
     *
     * @return array<int, WeekScheduleRecord>
     */
    private function indexWeeks(array $weeks): array
    {
        $indexed = [];
        foreach ($weeks as $week) {
            $indexed[$week->weekNumber] = $week;
        }

        return $indexed;
    }

    /**
     * @param list<EmployeeWeekRecord> $rows
     *
     * @return array<string, EmployeeWeekRecord>
     */
    private function indexRows(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[$row->staffId->toString()] = $row;
        }

        return $indexed;
    }

    /**
     * @param list<AreaId> $allowedAreaIds
     */
    private function isStaffInScope(StaffMemberRecord $staff, array $allowedAreaIds): bool
    {
        if ($allowedAreaIds === []) {
            return true;
        }

        if ($staff->areaId === null) {
            return false;
        }

        foreach ($allowedAreaIds as $allowedAreaId) {
            if ($allowedAreaId->equals($staff->areaId)) {
                return true;
            }
        }

        return false;
    }

    private function isProtectedAbsence(?DayEntryRecord $entry): bool
    {
        if ($entry === null || $entry->dayNote === null) {
            return false;
        }

        $category = $this->absenceCatalog->classify($entry->dayNote);
        if ($category === null) {
            return false;
        }

        return match ($category) {
            AbsenceCategory::FullPaid,
            AbsenceCategory::PartialQuarter,
            AbsenceCategory::PartialHalf,
            AbsenceCategory::PartialThreeQuarters,
            AbsenceCategory::NonWorkingDayTargetReduction,
            AbsenceCategory::UnpaidNoTargetReduction => true,
            AbsenceCategory::InfoOnly,
            AbsenceCategory::NoBreakOverride => false,
        };
    }

    private function hasExistingShift(?DayEntryRecord $entry): bool
    {
        return $entry !== null && ($entry->block1 !== null || $entry->block2 !== null || $entry->additionalBlocks !== [] || $entry->isFlextimeDay);
    }
}
