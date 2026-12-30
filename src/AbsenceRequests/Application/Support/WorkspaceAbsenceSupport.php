<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Support;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\OccupiedAbsenceRecord;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounterType;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\DailyShiftEntry;
use App\ShiftPlanning\Domain\RollingAccounts;
use App\ShiftPlanning\Domain\WeeklyBalanceCalculator;
use App\ShiftPlanning\Domain\WeeklyCalculationInput;

final readonly class WorkspaceAbsenceSupport
{
    public function __construct(
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
        private AbsenceQuotaEvaluator $quotaEvaluator = new AbsenceQuotaEvaluator(),
        private AbsenceScheduleApplier $scheduleApplier = new AbsenceScheduleApplier(),
        private WeeklyBalanceCalculator $balanceCalculator = new WeeklyBalanceCalculator(),
        private ?SickLeaveRecordRepositoryInterface $sickLeaveRepository = null,
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    /**
     * @param list<int> $years
     *
     * @return array<int, WorkspaceSnapshot>
     */
    public function loadSnapshotsForYears(FacilityId $facilityId, array $years): array
    {
        $snapshots = [];
        foreach (array_unique($years) as $year) {
            $snapshot = $this->workspaceRepository->load($facilityId, $year);
            if ($snapshot !== null) {
                $snapshots[$year] = $snapshot;
            }
        }

        return $snapshots;
    }

    /**
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     */
    public function findStaffMember(array $snapshotsByYear, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($snapshotsByYear as $snapshot) {
            foreach ($snapshot->staffMembers as $member) {
                if ($member->id->equals($staffId)) {
                    return $member;
                }
            }
        }

        return null;
    }

    /**
     * Collects all occupied absences across [fromDateIso..toDateIso] by combining approved absence requests
     * with existing schedule absence entries (Urlaub/AZV/RT/Mehrzeit/Ueberstunden).
     *
     * @param array<int, WorkspaceSnapshot>              $snapshotsByYear
     * @param array<int, array<int, array<int, string>>> $facilityDayNoticesByYearWeek
     *
     * @return list<OccupiedAbsenceRecord>
     */
    public function collectOccupiedAbsences(
        FacilityId $facilityId,
        string $fromDateIso,
        string $toDateIso,
        array $snapshotsByYear,
        array $facilityDayNoticesByYearWeek,
        ?ScheduleCodeCatalog $effectiveScheduleCodeCatalog = null,
    ): array {
        /** @var array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff */
        $outgoingSecondmentsByStaff = [];
        if ($this->secondmentLookup !== null) {
            foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($facilityId, $fromDateIso, $toDateIso) as $sec) {
                $outgoingSecondmentsByStaff[$sec->staffId][] = $sec;
            }
        }

        $occupied = $this->quotaEvaluator->extractScheduleAbsences(
            $snapshotsByYear,
            $outgoingSecondmentsByStaff,
            $effectiveScheduleCodeCatalog,
        );

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshotsByYear as $snapshot) {
            foreach ($snapshot->staffMembers as $member) {
                $staffById[$member->id->toString()] = $member;
            }
        }

        $fromDate = WorkdayRangeExpander::parseIsoDate($fromDateIso, 'Startdatum');
        $toDate = WorkdayRangeExpander::parseIsoDate($toDateIso, 'Enddatum');
        $approvedRequests = $this->absenceRequestRepository->findApprovedOverlappingRange($facilityId, $fromDate, $toDate);

        foreach ($approvedRequests as $request) {
            if ($request->getType()->isHourly()) {
                continue;
            }

            $staffKey = $request->getStaffIdString();
            $staff = $staffById[$staffKey] ?? null;
            if ($staff !== null && !$staff->isActive) {
                continue;
            }

            $clampedStart = max($request->getStartDateIso(), $fromDateIso);
            $clampedEnd = min($request->getEndDateIso(), $toDateIso);
            if ($clampedEnd < $clampedStart) {
                continue;
            }

            $slots = $this->rangeExpander->expand($clampedStart, $clampedEnd, $facilityDayNoticesByYearWeek);
            $staffAreaId = $staff?->areaId;
            $secondments = $outgoingSecondmentsByStaff[$staffKey] ?? [];

            foreach ($slots as $slot) {
                $slotDate = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum');
                if ($staff !== null && !$this->employmentResolver->isEmployedAndActiveOnDate($staff, $slotDate)) {
                    continue;
                }

                $isSecondedOut = false;
                foreach ($secondments as $sec) {
                    if ($sec->coversDate($slot->dateIso)) {
                        $isSecondedOut = true;
                        break;
                    }
                }
                if ($isSecondedOut) {
                    continue;
                }

                $occupied[] = new OccupiedAbsenceRecord(
                    dateIso: $slot->dateIso,
                    staffId: $request->getStaffId(),
                    areaId: $staffAreaId,
                );
            }
        }

        return $occupied;
    }

    /**
     * Applies an approved absence request onto all touched planning-year workspace snapshots and persists them.
     */
    public function applyRequestToWorkspace(AbsenceRequestEntity $request, ?FacilitySummary $facility = null): int
    {
        $years = $this->rangeExpander->resolveIsoYears($request->getStartDateIso(), $request->getEndDateIso());
        $snapshotsByYear = $this->loadSnapshotsForYears($request->getFacilityId(), $years);
        if ($snapshotsByYear === []) {
            return 0;
        }

        $notices = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);
        $workdays = $this->rangeExpander->expand($request->getStartDateIso(), $request->getEndDateIso(), $notices);
        if ($workdays === []) {
            return 0;
        }

        $this->applyWorkdaysToSnapshots(
            snapshotsByYear: $snapshotsByYear,
            staffId: $request->getStaffId(),
            workdays: $workdays,
            type: $request->getType(),
            hourlyWindow: $request->toTimeRange(),
            customCode: $request->getCustomCode(),
            facility: $facility,
        );

        return count($workdays);
    }

    /**
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     * @param list<WorkdaySlot>             $workdays
     */
    public function applyWorkdaysToSnapshots(
        array $snapshotsByYear,
        StaffId $staffId,
        array $workdays,
        AbsenceRequestType $type,
        ?TimeRange $hourlyWindow = null,
        ?string $customCode = null,
        ?FacilitySummary $facility = null,
    ): void {
        foreach ($snapshotsByYear as $snapshot) {
            if ($type === AbsenceRequestType::OvertimeReductionHourly && $hourlyWindow !== null) {
                $updated = $this->scheduleApplier->applyHourlyOvertimeReduction($snapshot, $staffId, $workdays, $hourlyWindow);
            } elseif ($type === AbsenceRequestType::CustomCode && $customCode !== null && trim($customCode) !== '') {
                $effectiveCatalog = $facility?->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates) ?? ScheduleCodeCatalog::merge(facilityCodes: $snapshot->scheduleCodeTemplates);
                $def = $effectiveCatalog->matchToken($customCode);
                $preserveShiftBlocks = $def !== null && in_array($def->effect, [ScheduleCodeEffect::HintOnly, ScheduleCodeEffect::NoBreakOverride], true);
                $updated = $this->scheduleApplier->applyCustomCodeToken(
                    snapshot: $snapshot,
                    staffId: $staffId,
                    workdays: $workdays,
                    customCode: $customCode,
                    preserveShiftBlocks: $preserveShiftBlocks,
                    catalogOverride: AbsenceCodeCatalog::withScheduleCodeCatalog($effectiveCatalog),
                );
            } else {
                $updated = $this->scheduleApplier->applyFullDayAbsence($snapshot, $staffId, $workdays, $type->canonicalDayNote());
            }

            if ($updated !== $snapshot) {
                $this->persistChangedWeeks($snapshot, $updated);
            }
        }
    }

    /**
     * Reverts an approved absence request from all touched planning-year snapshots cleanly,
     * preserving unrelated notes, day events, remarks, and actual corrections.
     */
    public function revertRequestFromWorkspace(AbsenceRequestEntity $request, ?FacilitySummary $facility = null): int
    {
        $years = $this->rangeExpander->resolveIsoYears($request->getStartDateIso(), $request->getEndDateIso());
        $snapshotsByYear = $this->loadSnapshotsForYears($request->getFacilityId(), $years);
        if ($snapshotsByYear === []) {
            return 0;
        }

        $notices = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);
        $workdays = $this->rangeExpander->expand($request->getStartDateIso(), $request->getEndDateIso(), $notices);
        if ($workdays === []) {
            return 0;
        }

        $type = $request->getType();
        $hourlyWindow = $request->toTimeRange();
        $expectedCanonicalNote = $request->getEffectiveCanonicalDayNote();
        foreach ($snapshotsByYear as $snapshot) {
            $catalogOverride = null;
            if ($type === AbsenceRequestType::CustomCode) {
                $effectiveCatalog = $facility?->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates) ?? ScheduleCodeCatalog::merge(facilityCodes: $snapshot->scheduleCodeTemplates);
                $catalogOverride = AbsenceCodeCatalog::withScheduleCodeCatalog($effectiveCatalog);
            }

            $updated = $type === AbsenceRequestType::OvertimeReductionHourly && $hourlyWindow !== null
                ? $this->scheduleApplier->removeHourlyOvertimeReduction($snapshot, $request->getStaffId(), $workdays, $hourlyWindow)
                : $this->scheduleApplier->removeFullDayAbsence($snapshot, $request->getStaffId(), $workdays, $expectedCanonicalNote, $catalogOverride);

            if ($updated !== $snapshot) {
                $this->persistChangedWeeks($snapshot, $updated);
            }
        }

        return count($workdays);
    }

    /**
     * Transitions an active Karenztag (KO) sick record to Krank mit Attest (KA) across all touched weeks.
     */
    public function convertKarenzToCertificateInWorkspace(SickLeaveRecordEntity $record): int
    {
        $years = $this->rangeExpander->resolveIsoYears($record->getStartDateIso(), $record->getEndDateIso());
        $snapshotsByYear = $this->loadSnapshotsForYears($record->getFacilityId(), $years);
        if ($snapshotsByYear === []) {
            return 0;
        }

        $notices = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);
        $workdays = $this->rangeExpander->expand($record->getStartDateIso(), $record->getEndDateIso(), $notices);
        if ($workdays === []) {
            return 0;
        }

        foreach ($snapshotsByYear as $snapshot) {
            $updated = $this->scheduleApplier->replaceSickLeaveDayNote(
                snapshot: $snapshot,
                staffId: $record->getStaffId(),
                workdays: $workdays,
                fromCanonicalNote: SickLeaveType::Karenztag->value,
                toCanonicalNote: SickLeaveType::KrankMitAttest->value,
            );

            if ($updated !== $snapshot) {
                $this->persistChangedWeeks($snapshot, $updated);
            }
        }

        return count($workdays);
    }

    /**
     * Persists only weeks that actually changed between two snapshots of the same year,
     * falling back to full-snapshot save only when no ScopedWorkspaceWriterInterface is available.
     */
    public function persistChangedWeeks(WorkspaceSnapshot $before, WorkspaceSnapshot $after): void
    {
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter === null) {
            $this->workspaceRepository->save($after);

            return;
        }

        /** @var array<int, WeekScheduleRecord> $beforeByNumber */
        $beforeByNumber = [];
        foreach ($before->weeks as $week) {
            $beforeByNumber[$week->weekNumber] = $week;
        }

        /** @var array<int, WeekScheduleRecord> $afterByNumber */
        $afterByNumber = [];
        /** @var list<WeekScheduleRecord> $weeksToSave */
        $weeksToSave = [];
        foreach ($after->weeks as $week) {
            $afterByNumber[$week->weekNumber] = $week;
            if (!isset($beforeByNumber[$week->weekNumber]) || $beforeByNumber[$week->weekNumber] != $week) {
                $weeksToSave[] = $week;
            }
        }

        if ($weeksToSave !== []) {
            $scopedWriter->saveWeeks($after->facilityId, $after->planningYear, $weeksToSave);
        }

        foreach (array_keys($beforeByNumber) as $weekNumber) {
            if (!isset($afterByNumber[$weekNumber])) {
                $scopedWriter->deleteWeek($after->facilityId, $after->planningYear, $weekNumber);
            }
        }
    }

    /**
     * Collects distinct calendar dates (Y-m-d) where a staff member already has a Karenztag (KO)
     * in each requested calendar year, deduplicating schedule entries and sick leave records.
     *
     * @param list<int>                     $calendarYears
     * @param array<int, WorkspaceSnapshot> $preloadedSnapshotsByYear
     *
     * @return array<int, array<string, true>> keyed by calendarYear -> dateIso -> true
     */
    public function collectUsedKarenzDatesByCalendarYear(
        FacilityId $facilityId,
        StaffId $staffId,
        array $calendarYears,
        array $preloadedSnapshotsByYear = [],
    ): array {
        $uniqueYears = array_values(array_unique($calendarYears));
        /** @var array<int, array<string, true>> $datesByYear */
        $datesByYear = [];
        $neededIsoYears = [];
        foreach ($uniqueYears as $year) {
            $datesByYear[$year] = [];
            foreach ($this->rangeExpander->resolveIsoYears(sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)) as $isoYear) {
                $neededIsoYears[$isoYear] = $isoYear;
            }
        }

        $snapshotsByYear = $preloadedSnapshotsByYear;
        $missingYears = array_values(array_diff(array_values($neededIsoYears), array_keys($snapshotsByYear)));
        if ($missingYears !== []) {
            foreach ($this->loadSnapshotsForYears($facilityId, $missingYears) as $yr => $snap) {
                $snapshotsByYear[$yr] = $snap;
            }
        }

        $staffKey = $staffId->toString();
        $notices = WorkdayRangeExpander::extractFacilityDayNoticesByYearWeek($snapshotsByYear);

        foreach ($snapshotsByYear as $isoYear => $snapshot) {
            $maxWeeks = IsoWeek::weeksInYear($isoYear);
            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber < 1 || $week->weekNumber > $maxWeeks) {
                    continue;
                }
                $isoWeek = new IsoWeek($isoYear, $week->weekNumber);
                $workdays = $isoWeek->workdays();
                foreach ($week->employeeRows as $row) {
                    if ($row->staffId->toString() !== $staffKey) {
                        continue;
                    }
                    foreach ($row->days as $dayOfWeek => $dayEntry) {
                        if ($dayOfWeek < 1 || $dayOfWeek > 5) {
                            continue;
                        }
                        if ($this->absenceCatalog->annualCounterType($dayEntry->dayNote) !== AnnualCounterType::Karenztag) {
                            continue;
                        }
                        $date = $workdays[$dayOfWeek - 1];
                        $calYear = (int) $date->format('Y');
                        if (isset($datesByYear[$calYear])) {
                            $datesByYear[$calYear][$date->format('Y-m-d')] = true;
                        }
                    }
                }
            }
        }

        if ($this->sickLeaveRepository !== null) {
            foreach ($this->sickLeaveRepository->findByFacilityAndStaff($facilityId, $staffId) as $record) {
                if ($record->getSickLeaveType() !== SickLeaveType::Karenztag) {
                    continue;
                }
                $slots = $this->rangeExpander->expand($record->getStartDateIso(), $record->getEndDateIso(), $notices);
                foreach ($slots as $slot) {
                    $calYear = (int) substr($slot->dateIso, 0, 4);
                    if (isset($datesByYear[$calYear])) {
                        $datesByYear[$calYear][$slot->dateIso] = true;
                    }
                }
            }
        }

        return $datesByYear;
    }

    /**
     * Calculates current rolling leave/AZV/RT/overtime balances for a staff member across the planning year.
     *
     * @return array{
     *     remainingLeaveDays: float,
     *     remainingAzvDays: float,
     *     remainingRegenerationDays: float,
     *     overtimeBalanceMinutes: int,
     *     overtimeBalanceFormatted: string,
     * }
     */
    public function calculateStaffBalances(
        FacilitySummary $facility,
        WorkspaceSnapshot $snapshot,
        StaffMemberRecord $staff,
    ): array {
        $breakMode = match ($facility->breakCalculationSetting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };

        $weeksByNumber = [];
        $rowsByWeek = [];
        $staffKey = $staff->id->toString();
        foreach ($snapshot->weeks as $week) {
            $weeksByNumber[$week->weekNumber] = $week->facilityDayNotices;
            foreach ($week->employeeRows as $row) {
                if ($row->staffId->toString() === $staffKey) {
                    $rowsByWeek[$week->weekNumber] = $row;
                    break;
                }
            }
        }

        $overtime = Minutes::fromInt($staff->overtimeCarryoverMinutes);
        $accounts = new RollingAccounts(
            vacationDays: round($staff->annualLeaveDays + $staff->additionalLeaveDays + $staff->carryoverLeaveDays, 2),
            azvDays: $staff->azvDays,
            regenerationDays: $staff->regenerationDays,
        );

        $totalWeeks = IsoWeek::weeksInYear($snapshot->planningYear);
        for ($weekNumber = 1; $weekNumber <= $totalWeeks; ++$weekNumber) {
            $weekRow = $rowsByWeek[$weekNumber] ?? null;
            $notices = $weeksByNumber[$weekNumber] ?? [];

            $result = $this->balanceCalculator->calculate(new WeeklyCalculationInput(
                baseWorkdays: $weekRow->weeklyWorkDaysOverride ?? $staff->weeklyWorkDays,
                contractWeeklyHours: $staff->weeklyHours,
                days: $this->buildDailyEntries($weekRow, $notices),
                isYouth: $staff->isMinor,
                breakMode: $breakMode,
                previousOvertimeBalance: $overtime,
                previousAccounts: $accounts,
            ));

            $overtime = $result->newOvertimeBalance;
            $accounts = $result->accounts;
        }

        return [
            'remainingLeaveDays' => $accounts->vacationDays,
            'remainingAzvDays' => $accounts->azvDays,
            'remainingRegenerationDays' => $accounts->regenerationDays,
            'overtimeBalanceMinutes' => $overtime->toInt(),
            'overtimeBalanceFormatted' => $overtime->formatSigned(),
        ];
    }

    /**
     * @param array<int, string> $facilityDayNotices
     *
     * @return list<DailyShiftEntry>
     */
    private function buildDailyEntries(?EmployeeWeekRecord $weekRow, array $facilityDayNotices): array
    {
        $entries = [];
        for ($day = 1; $day <= 7; ++$day) {
            $record = $weekRow?->days[$day] ?? null;
            $additionalRanges = [];
            if ($record !== null) {
                foreach ($record->additionalBlocks as $extraBlock) {
                    $range = $this->toRange($extraBlock);
                    if ($range !== null) {
                        $additionalRanges[] = $range;
                    }
                }
            }
            $entries[] = new DailyShiftEntry(
                firstBlock: $this->toRange($record?->block1),
                secondBlock: $this->toRange($record?->block2),
                note: $record?->dayNote,
                facilityDayInfo: $facilityDayNotices[$day] ?? null,
                manualBreakCorrection: Minutes::fromInt($record->manualBreakCorrectionMinutes ?? 0),
                manualOvertimeCorrectionDecimalHours: $record->manualOvertimeCorrectionDecimal ?? 0.0,
                manualOvertimeCorrectionTime: Minutes::fromInt($record->manualOvertimeCorrectionMinutes ?? 0),
                overrideWeeklyTargetHours: $record?->weeklyHoursOverride,
                additionalBlocks: $additionalRanges,
            );
        }

        return $entries;
    }

    private function toRange(?ShiftBlockRecord $record): ?TimeRange
    {
        if ($record === null) {
            return null;
        }

        $start = new TimeOfDay($record->startHour, $record->startMinute);
        if ($record->endHour === 24 && $record->endMinute === 0) {
            return TimeRange::untilMidnight($start);
        }

        return new TimeRange(
            start: $start,
            end: new TimeOfDay($record->endHour, $record->endMinute),
        );
    }
}
