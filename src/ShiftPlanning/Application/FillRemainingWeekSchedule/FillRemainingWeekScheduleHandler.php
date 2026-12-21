<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\FillRemainingWeekSchedule;

use App\Contracts\Automation\AutoScheduleFillPortInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Application\MultiYearScheduleWorkspaceResolver;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;
use App\ShiftPlanning\Domain\ShiftBlockInput;

final readonly class FillRemainingWeekScheduleHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private AutoScheduleFillPortInterface $autoScheduleFillPort,
        private WeekScheduleCalculatorService $calculatorService = new WeekScheduleCalculatorService(),
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function handle(FillRemainingWeekScheduleQuery $query): FillRemainingWeekScheduleResult
    {
        $isoWeek = new IsoWeek($query->year, $query->weekNumber);

        if (!$this->policy->canEditAny($query->actor)) {
            throw new ScheduleAccessDeniedException('Keine Bearbeitungsberechtigung fuer die automatische Ergaenzung.');
        }

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($query->facilityId);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $currentCalendarYear = $this->clock !== null ? (int) $this->clock->now()->format('Y') : $query->year;
        $resolver = new MultiYearScheduleWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $resolved = $resolver->resolveForWeek($facility, $areas, $isoWeek, $currentCalendarYear);
        if ($resolved === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($query->facilityId, $query->year);
        }

        $snapshot = $resolved['snapshot'];

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshot->staffMembers as $member) {
            $staffById[$member->id->toString()] = $member;
        }

        $existingWeek = null;
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber === $query->weekNumber) {
                $existingWeek = $weekRecord;
                break;
            }
        }

        $existingNotices = $existingWeek->facilityDayNotices ?? [];
        $effectiveNotices = $existingNotices;
        if ($query->facilityDayNotices !== null) {
            $normalizedNotices = $this->normalizeFacilityNotices($query->facilityDayNotices);
            if ($normalizedNotices !== $existingNotices && !$this->policy->canEditFacilityNotices($query->actor)) {
                throw new ScheduleAccessDeniedException('Keine Berechtigung zum Aendern einrichtungsweiter Tagesinfos.');
            }
            if ($this->policy->canEditFacilityNotices($query->actor)) {
                $effectiveNotices = $normalizedNotices;
            }
        }

        /** @var array<string, EmployeeWeekRecord> $draftRowsByStaffId */
        $draftRowsByStaffId = [];
        if ($existingWeek !== null) {
            foreach ($existingWeek->employeeRows as $existingRow) {
                $draftRowsByStaffId[$existingRow->staffId->toString()] = $existingRow;
            }
        }

        $canEditOvertime = $this->policy->canEditOvertimeCorrections($query->actor);
        foreach ($query->employeeRows as $rowInput) {
            $staffIdString = $rowInput->staffId->toString();
            $staff = $staffById[$staffIdString] ?? null;
            if ($staff === null) {
                throw new ScheduleInputValidationException(sprintf('Unbekannter Mitarbeiter "%s".', $staffIdString));
            }

            if (!$this->policy->canEditStaffRow($query->actor, $staff)) {
                throw new ScheduleAccessDeniedException(sprintf('Keine Bearbeitungsberechtigung fuer "%s" in diesem Bereich.', $staff->displayName));
            }

            $existingRow = $draftRowsByStaffId[$staffIdString] ?? null;
            $draftRecord = $this->buildEmployeeWeekRecord($rowInput, $existingRow, $staff->displayName, $canEditOvertime);
            if ($draftRecord === null) {
                unset($draftRowsByStaffId[$staffIdString]);
            } else {
                $draftRowsByStaffId[$staffIdString] = $draftRecord;
            }
        }

        // Build an in-memory draft snapshot including unsaved browser entries (never persisted here)
        $draftWeeks = [];
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber !== $query->weekNumber) {
                $draftWeeks[] = $weekRecord;
            }
        }
        $draftWeeks[] = new WeekScheduleRecord(
            weekNumber: $query->weekNumber,
            facilityDayNotices: $effectiveNotices,
            employeeRows: array_values($draftRowsByStaffId),
        );
        $draftSnapshot = $snapshot->withWeeks($draftWeeks);

        $allowedAreaIds = $query->actor->highestRole() === UserRole::Planer
            ? $query->actor->getAllowedAreaIds()
            : [];

        $variationSeed = max(0, $query->variationSeed);

        $fillResult = $this->autoScheduleFillPort->fillRemainingForWeek(
            snapshot: $draftSnapshot,
            weekNumber: $query->weekNumber,
            allowedAreaIds: $allowedAreaIds,
            includeWeekend: $query->includeWeekend,
            variationSeed: $variationSeed,
            replaceAutoGenerated: $query->replaceAutoGenerated,
        );

        // Merge filled week into in-memory snapshot for full metric, rolling balance, and validation calculation
        $filledWeeks = [];
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber !== $query->weekNumber) {
                $filledWeeks[] = $weekRecord;
            }
        }
        $filledWeeks[] = $fillResult->filledWeek;
        $filledSnapshot = $snapshot->withWeeks($filledWeeks);

        $snapshotsByYear = $resolved['snapshotsByYear'];
        $snapshotsByYear[$query->year] = $filledSnapshot;

        $weekView = $this->calculatorService->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $filledSnapshot,
            isoWeek: $isoWeek,
            actor: $query->actor,
            selectedAreaId: $query->filterAreaId,
            requestedDetailLevel: $query->requestedDetailLevel,
            isDirty: $resolved['isDirty'],
            snapshotsByYear: $snapshotsByYear,
            availableYears: $resolved['availableYears'],
            requestedShowWeekend: $query->requestedShowWeekend || $query->includeWeekend,
        );

        if ($query->replaceAutoGenerated) {
            $summaryMessage = $fillResult->assignedShiftsCount > 0
                ? sprintf(
                    'Vorschlag #%d: %d Auto-Dienste neu ausgewuerfelt, %d manuelle Dienste beibehalten - bitte pruefen und speichern.',
                    $variationSeed + 1,
                    $fillResult->assignedShiftsCount,
                    $fillResult->preservedManualShiftsCount,
                )
                : sprintf(
                    'Keine weiteren Auto-Dienste neu berechenbar (%d manuelle Dienste und %d Abwesenheiten beibehalten).',
                    $fillResult->preservedManualShiftsCount,
                    $fillResult->preservedAbsencesCount,
                );
        } else {
            $summaryMessage = $fillResult->assignedShiftsCount > 0
                ? sprintf(
                    '%d offene Dienste automatisch ergaenzt, %d manuelle Dienste beibehalten - bitte pruefen und speichern.',
                    $fillResult->assignedShiftsCount,
                    $fillResult->preservedManualShiftsCount,
                )
                : sprintf(
                    'Keine weiteren offenen Dienste ergaenzbar (%d manuelle Dienste und %d Abwesenheiten beibehalten).',
                    $fillResult->preservedManualShiftsCount,
                    $fillResult->preservedAbsencesCount,
                );
        }

        return new FillRemainingWeekScheduleResult(
            schedule: $weekView,
            assignedShiftsCount: $fillResult->assignedShiftsCount,
            preservedManualShiftsCount: $fillResult->preservedManualShiftsCount,
            preservedAbsencesCount: $fillResult->preservedAbsencesCount,
            diagnosticMessages: $fillResult->diagnosticMessages,
            summaryMessage: $summaryMessage,
            variationSeed: $variationSeed,
            autoGeneratedCount: $weekView->autoGeneratedCellCount,
        );
    }

    /**
     * @param array<int, string> $rawNotices
     *
     * @return array<int, string>
     */
    private function normalizeFacilityNotices(array $rawNotices): array
    {
        $normalized = [];
        foreach ($rawNotices as $day => $notice) {
            if ($day < 1 || $day > 7) {
                throw new ScheduleInputValidationException(sprintf('Ungueltiger Wochentag %d fuer Tagesinfo.', $day));
            }

            $trimmed = trim($notice);
            if ($trimmed !== '') {
                $normalized[$day] = $trimmed;
            }
        }

        ksort($normalized);

        return $normalized;
    }

    private function buildEmployeeWeekRecord(
        EmployeeWeekInput $input,
        ?EmployeeWeekRecord $existingRow,
        string $employeeName,
        bool $canEditOvertime,
    ): ?EmployeeWeekRecord {
        if ($input->weeklyWorkDaysOverride !== null && ($input->weeklyWorkDaysOverride < 1 || $input->weeklyWorkDaysOverride > 5)) {
            throw new ScheduleInputValidationException(sprintf('%s: Wochenarbeitstage muessen zwischen 1 und 5 liegen.', $employeeName));
        }

        /** @var array<int, DayEntryRecord> $days */
        $days = [];
        for ($day = 1; $day <= 7; ++$day) {
            $dayInput = $input->days[$day] ?? null;
            $existingDay = $existingRow?->days[$day] ?? null;

            $block1 = $dayInput !== null
                ? $this->parseCompleteBlock($dayInput->block1Start, $dayInput->block1End, $employeeName, $day, 1)
                : null;
            $block2 = $dayInput !== null
                ? $this->parseCompleteBlock($dayInput->block2Start, $dayInput->block2End, $employeeName, $day, 2)
                : null;

            /** @var list<ShiftBlockRecord> $additionalBlocks */
            $additionalBlocks = [];
            if ($dayInput !== null) {
                foreach ($dayInput->additionalBlocks as $extraIdx => $extraPair) {
                    $parsedExtra = $this->parseCompleteBlock($extraPair['start'], $extraPair['end'], $employeeName, $day, $extraIdx + 3);
                    if ($parsedExtra !== null) {
                        $additionalBlocks[] = $parsedExtra;
                    }
                }
            }

            $rawNote = $dayInput?->dayNote;
            $dayNote = ($rawNote !== null && trim($rawNote) !== '') ? trim($rawNote) : null;

            $manualBreak = $dayInput->manualBreakCorrectionMinutes ?? 0;
            if ($manualBreak < -480 || $manualBreak > 480) {
                throw new ScheduleInputValidationException(sprintf('%s, Tag %d: Pausenkorrektur muss zwischen -480 und 480 Minuten liegen.', $employeeName, $day));
            }

            $overtimeDecimal = $canEditOvertime
                ? ($dayInput->manualOvertimeCorrectionDecimal ?? 0.0)
                : ($existingDay->manualOvertimeCorrectionDecimal ?? 0.0);
            $overtimeMinutes = $canEditOvertime
                ? ($dayInput->manualOvertimeCorrectionMinutes ?? 0)
                : ($existingDay->manualOvertimeCorrectionMinutes ?? 0);
            $weeklyHoursOverride = $dayInput?->weeklyHoursOverride;
            $timesheetRemarkOverride = $existingDay?->timesheetRemarkOverride;
            $employeeTimesheetNote = $existingDay?->employeeTimesheetNote;
            $dayEvents = $existingDay->dayEvents ?? [];
            $isFlextimeDay = $dayInput->isFlextimeDay ?? ($existingDay->isFlextimeDay ?? false);
            $flextimeLabel = $isFlextimeDay
                ? trim($dayInput->flextimeLabel ?? ($existingDay->flextimeLabel ?? ''))
                : '';

            $isEmptyDay = $block1 === null
                && $block2 === null
                && $additionalBlocks === []
                && $existingDay?->actualBlock1 === null
                && $dayNote === null
                && $manualBreak === 0
                && $overtimeDecimal === 0.0
                && $overtimeMinutes === 0
                && $weeklyHoursOverride === null
                && $timesheetRemarkOverride === null
                && $employeeTimesheetNote === null
                && $dayEvents === []
                && !$isFlextimeDay;

            if ($isEmptyDay) {
                continue;
            }

            $isAutoGenerated = false;
            if ($dayInput?->autoGenerated === true) {
                $isAutoGenerated = true;
            } elseif ($dayInput?->autoGenerated === null && $existingDay !== null && $existingDay->autoGenerated) {
                $isAutoGenerated = $existingDay->block1 == $block1
                    && $existingDay->block2 == $block2
                    && $existingDay->additionalBlocks == $additionalBlocks
                    && $existingDay->dayNote === $dayNote
                    && $existingDay->isFlextimeDay === $isFlextimeDay
                    && $existingDay->flextimeLabel === $flextimeLabel;
            }

            try {
                $days[$day] = new DayEntryRecord(
                    dayOfWeek: $day,
                    block1: $block1,
                    block2: $block2,
                    dayNote: $dayNote,
                    manualBreakCorrectionMinutes: $manualBreak,
                    manualOvertimeCorrectionDecimal: $overtimeDecimal,
                    manualOvertimeCorrectionMinutes: $overtimeMinutes,
                    weeklyHoursOverride: $weeklyHoursOverride,
                    timesheetRemarkOverride: $timesheetRemarkOverride,
                    actualBlock1: $existingDay?->actualBlock1,
                    actualBlock2: $existingDay?->actualBlock2,
                    actualBreakCorrectionMinutes: $existingDay?->actualBreakCorrectionMinutes,
                    actualCorrectionReason: $existingDay?->actualCorrectionReason,
                    actualRecordedByDisplayName: $existingDay?->actualRecordedByDisplayName,
                    dayEvents: $dayEvents,
                    additionalBlocks: $additionalBlocks,
                    actualAdditionalBlocks: $existingDay->actualAdditionalBlocks ?? [],
                    employeeTimesheetNote: $employeeTimesheetNote,
                    autoGenerated: $isAutoGenerated,
                    isFlextimeDay: $isFlextimeDay,
                    flextimeLabel: $flextimeLabel,
                );
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException(sprintf('%s, Tag %d: %s', $employeeName, $day, $exception->getMessage()), previous: $exception);
            }
        }

        if ($days === [] && $input->weeklyWorkDaysOverride === null && !$input->extraRowVisible) {
            return null;
        }

        return new EmployeeWeekRecord(
            staffId: $input->staffId,
            days: $days,
            weeklyWorkDaysOverride: $input->weeklyWorkDaysOverride,
            extraRowVisible: $input->extraRowVisible,
        );
    }

    private function parseCompleteBlock(
        ?string $start,
        ?string $end,
        string $employeeName,
        int $dayOfWeek,
        int $blockNumber,
    ): ?ShiftBlockRecord {
        try {
            $blockInput = ShiftBlockInput::fromStrings($start, $end);
        } catch (\InvalidArgumentException $exception) {
            throw new ScheduleInputValidationException(sprintf('%s, Tag %d, Block %d: Ungueltige Zeitangabe (%s).', $employeeName, $dayOfWeek, $blockNumber, $exception->getMessage()), previous: $exception);
        }

        if ($blockInput->isEmpty()) {
            return null;
        }

        if ($blockInput->isIncomplete() || $blockInput->start === null || $blockInput->end === null) {
            throw new ScheduleInputValidationException(sprintf('%s, Tag %d, Block %d: Start- und Endzeit muessen zusammen angegeben werden.', $employeeName, $dayOfWeek, $blockNumber));
        }

        return new ShiftBlockRecord(
            startHour: $blockInput->start->hour,
            startMinute: $blockInput->start->minute,
            endHour: $blockInput->end->hour,
            endMinute: $blockInput->end->minute,
        );
    }
}
