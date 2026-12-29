<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\FillRemainingWeekSchedule;

use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Automation\AutoScheduleFillPortInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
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
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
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

        $allDays = $isoWeek->allDays();
        $weekFromIso = $allDays[0]->format('Y-m-d');
        $weekToIso = $allDays[6]->format('Y-m-d');

        /** @var array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff */
        $outgoingSecondmentsByStaff = [];
        /** @var array<string, list<StaffSecondmentRecord>> $incomingSecondmentsByStaff */
        $incomingSecondmentsByStaff = [];
        if ($this->secondmentLookup !== null) {
            foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($facility->id, $weekFromIso, $weekToIso) as $sec) {
                $outgoingSecondmentsByStaff[$sec->staffId][] = $sec;
            }
            foreach ($this->secondmentLookup->findActiveForTargetFacilityInRange($facility->id, $weekFromIso, $weekToIso) as $sec) {
                if (!isset($staffById[$sec->staffId])) {
                    $incomingSecondmentsByStaff[$sec->staffId][] = $sec;
                }
            }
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
        /** @var array<string, ?EmployeeWeekRecord> $preservedSecondedRows */
        $preservedSecondedRows = [];
        foreach (array_keys($incomingSecondmentsByStaff) as $secondedStaffIdKey) {
            if (isset($draftRowsByStaffId[$secondedStaffIdKey])) {
                $preservedSecondedRows[$secondedStaffIdKey] = $draftRowsByStaffId[$secondedStaffIdKey];
            }
        }

        foreach ($query->employeeRows as $rowInput) {
            $staffIdString = $rowInput->staffId->toString();
            if (isset($incomingSecondmentsByStaff[$staffIdString])) {
                $existingRow = $draftRowsByStaffId[$staffIdString] ?? null;
                $draftRecord = $this->buildEmployeeWeekRecord($rowInput, $existingRow, 'Aushilfe', false);
                $preservedSecondedRows[$staffIdString] = $draftRecord;
                if ($draftRecord === null) {
                    unset($draftRowsByStaffId[$staffIdString]);
                } else {
                    $draftRowsByStaffId[$staffIdString] = $draftRecord;
                }
                continue;
            }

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

        // Pin incoming seconded rows and resolve read-only coverage proxies so the solver
        // counts their shifts toward area coverage without ever scheduling or mutating them.
        /** @var list<StaffMemberRecord> $incomingSolverProxies */
        $incomingSolverProxies = [];
        /** @var array<string, EmployeeWeekRecord> $solverRowsByStaffId */
        $solverRowsByStaffId = $draftRowsByStaffId;
        if ($incomingSecondmentsByStaff !== []) {
            /** @var array<string, ?WorkspaceSnapshot> $sourceSnapshotsByFacilityId */
            $sourceSnapshotsByFacilityId = [];
            foreach ($incomingSecondmentsByStaff as $secondedStaffIdKey => $secList) {
                $secondedRow = $solverRowsByStaffId[$secondedStaffIdKey] ?? null;
                if ($secondedRow === null) {
                    continue;
                }

                $pinnedDays = [];
                for ($day = 1; $day <= 7; ++$day) {
                    $entry = $secondedRow->days[$day] ?? null;
                    if ($entry === null) {
                        continue;
                    }
                    $pinnedDays[$day] = new DayEntryRecord(
                        dayOfWeek: $day,
                        block1: $entry->block1,
                        block2: $entry->block2,
                        dayNote: $entry->dayNote,
                        manualBreakCorrectionMinutes: $entry->manualBreakCorrectionMinutes,
                        manualOvertimeCorrectionDecimal: $entry->manualOvertimeCorrectionDecimal,
                        manualOvertimeCorrectionMinutes: $entry->manualOvertimeCorrectionMinutes,
                        weeklyHoursOverride: $entry->weeklyHoursOverride,
                        timesheetRemarkOverride: $entry->timesheetRemarkOverride,
                        actualBlock1: $entry->actualBlock1,
                        actualBlock2: $entry->actualBlock2,
                        actualBreakCorrectionMinutes: $entry->actualBreakCorrectionMinutes,
                        actualCorrectionReason: $entry->actualCorrectionReason,
                        actualRecordedByDisplayName: $entry->actualRecordedByDisplayName,
                        dayEvents: $entry->dayEvents,
                        additionalBlocks: $entry->additionalBlocks,
                        actualAdditionalBlocks: $entry->actualAdditionalBlocks,
                        employeeTimesheetNote: $entry->employeeTimesheetNote,
                        autoGenerated: false,
                        isFlextimeDay: $entry->isFlextimeDay,
                        flextimeLabel: $entry->flextimeLabel,
                        planningState: PlanningCellState::Pinned,
                    );
                }

                $solverRowsByStaffId[$secondedStaffIdKey] = new EmployeeWeekRecord(
                    staffId: $secondedRow->staffId,
                    days: $pinnedDays,
                    weeklyWorkDaysOverride: $secondedRow->weeklyWorkDaysOverride,
                    extraRowVisible: $secondedRow->extraRowVisible,
                );

                $incomingSolverProxies[] = $this->resolveIncomingSolverProxy(
                    secondments: $secList,
                    planningYear: $isoWeek->year,
                    allDays: $allDays,
                    populatedDays: $pinnedDays,
                    sourceSnapshotsByFacilityId: $sourceSnapshotsByFacilityId,
                );
            }
        }

        // Build an in-memory draft snapshot including unsaved browser entries (never persisted here)
        $draftWeeks = [];
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber !== $query->weekNumber) {
                $draftWeeks[] = $weekRecord;
            }
        }
        $draftWeeks[] = $existingWeek !== null
            ? $existingWeek->withDraftContent($effectiveNotices, array_values($solverRowsByStaffId))
            : new WeekScheduleRecord(
                weekNumber: $query->weekNumber,
                facilityDayNotices: $effectiveNotices,
                employeeRows: array_values($solverRowsByStaffId),
            );
        $draftSnapshot = $snapshot->withWeeks($draftWeeks);

        // Mark outgoing seconded days as inactive in the solver input so AutoSchedule never double-books them,
        // and append pinned incoming proxies so coverage calculations include seconded-in staff.
        if ($outgoingSecondmentsByStaff !== [] || $incomingSolverProxies !== []) {
            $solverStaff = [];
            foreach ($draftSnapshot->staffMembers as $member) {
                $secList = $outgoingSecondmentsByStaff[$member->id->toString()] ?? [];
                if ($secList === []) {
                    $solverStaff[] = $member;
                    continue;
                }

                $extraInactive = $member->inactivePeriods;
                foreach ($secList as $sec) {
                    $extraInactive[] = new InactivePeriodRecord(
                        type: InactivePeriodType::Deaktiviert,
                        fromDate: $sec->startDate,
                        toDate: $sec->endDate,
                        note: 'Abordnung',
                    );
                }

                $solverStaff[] = $member->withActiveAndInactivePeriods($member->isActive, $extraInactive);
            }
            foreach ($incomingSolverProxies as $proxy) {
                $solverStaff[] = $proxy;
            }
            $draftSnapshot = $draftSnapshot->withStaffMembers($solverStaff);
        }

        $allowedAreaIds = $query->actor->highestRole() === UserRole::Planer
            ? $query->actor->getAllowedAreaIds()
            : [];

        $variationSeed = max(0, $query->variationSeed);
        $effectivePlanningMode = $query->planningMode
            ?? ($draftSnapshot->automationConfig->defaultPlanningMode ?? AutoPlanningMode::Rules);

        $beforeAutoSignature = $this->computeReplaceableAutoSignature($draftRowsByStaffId, $staffById, $query->actor);

        $fillResult = $this->autoScheduleFillPort->fillRemainingForWeek(
            snapshot: $draftSnapshot,
            weekNumber: $query->weekNumber,
            allowedAreaIds: $allowedAreaIds,
            includeWeekend: $query->includeWeekend,
            variationSeed: $variationSeed,
            replaceAutoGenerated: $query->replaceAutoGenerated,
            planningMode: $effectivePlanningMode,
        );

        // Merge filled week into in-memory snapshot for full metric, rolling balance, and validation calculation
        $filledWeek = $fillResult->filledWeek;
        if ($existingWeek !== null && $existingWeek->isPublished() && !$filledWeek->isPublished()) {
            $filledWeek = $existingWeek->withDraftContent(
                facilityDayNotices: $filledWeek->facilityDayNotices,
                employeeRows: $filledWeek->employeeRows,
            );
        }
        if ($incomingSecondmentsByStaff !== []) {
            $cleanedRows = [];
            foreach ($filledWeek->employeeRows as $filledRow) {
                $rowStaffKey = $filledRow->staffId->toString();
                if (isset($incomingSecondmentsByStaff[$rowStaffKey])) {
                    continue;
                }
                $cleanedRows[] = $filledRow;
            }
            foreach ($preservedSecondedRows as $preservedRow) {
                if ($preservedRow !== null) {
                    $cleanedRows[] = $preservedRow;
                }
            }
            $filledWeek = $filledWeek->withDraftContent($filledWeek->facilityDayNotices, $cleanedRows);
        }

        /** @var array<string, EmployeeWeekRecord> $filledRowsByStaffId */
        $filledRowsByStaffId = [];
        foreach ($filledWeek->employeeRows as $filledRow) {
            $filledRowsByStaffId[$filledRow->staffId->toString()] = $filledRow;
        }
        $afterAutoSignature = $this->computeReplaceableAutoSignature($filledRowsByStaffId, $staffById, $query->actor);
        $changedCells = $this->computeChangedCells($draftRowsByStaffId, $filledRowsByStaffId, $staffById, $query->actor);
        $noAlternativeFound = $query->replaceAutoGenerated && $beforeAutoSignature === $afterAutoSignature;

        $filledWeeks = [];
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber !== $query->weekNumber) {
                $filledWeeks[] = $weekRecord;
            }
        }
        $filledWeeks[] = $filledWeek;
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
            today: $this->clock?->today(),
            now: $this->clock?->now(),
        );

        if ($query->replaceAutoGenerated) {
            if ($noAlternativeFound) {
                $summaryMessage = 'Keine weitere gueltige Alternative gefunden - alle manuellen und fixierten Dienste blieben unveraendert.';
            } else {
                $summaryMessage = $fillResult->assignedShiftsCount > 0
                    ? sprintf(
                        'Vorschlag #%d: %d Auto-Dienste neu vervollstaendigt, %d manuelle Dienste beibehalten - bitte pruefen und speichern.',
                        $variationSeed + 1,
                        $fillResult->assignedShiftsCount,
                        $fillResult->preservedManualShiftsCount,
                    )
                    : sprintf(
                        'Keine weiteren Auto-Dienste neu berechenbar (%d manuelle Dienste und %d Abwesenheiten beibehalten).',
                        $fillResult->preservedManualShiftsCount,
                        $fillResult->preservedAbsencesCount,
                    );
            }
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
            infoNotes: $fillResult->infoNotes,
            changedCells: $changedCells,
            planningMode: $effectivePlanningMode,
            noAlternativeFound: $noAlternativeFound,
        );
    }

    /**
     * @param array<string, EmployeeWeekRecord> $rowsByStaffId
     * @param array<string, StaffMemberRecord>  $staffById
     */
    private function computeReplaceableAutoSignature(
        array $rowsByStaffId,
        array $staffById,
        AuthenticatedActorInterface $actor,
    ): string {
        $parts = [];
        foreach ($staffById as $staffKey => $staff) {
            if (!$this->policy->canEditStaffRow($actor, $staff)) {
                continue;
            }
            $row = $rowsByStaffId[$staffKey] ?? null;
            if ($row === null) {
                continue;
            }
            for ($day = 1; $day <= 7; ++$day) {
                $entry = $row->days[$day] ?? null;
                if ($entry === null || !$entry->autoGenerated || $entry->planningState->isProtectedFromAutoSchedule()) {
                    continue;
                }
                $parts[] = $staffKey.'|'.$day.'|'.$this->cellCanonicalSignature($entry);
            }
        }
        sort($parts);

        return implode("\n", $parts);
    }

    /**
     * @param array<string, EmployeeWeekRecord> $beforeRowsByStaffId
     * @param array<string, EmployeeWeekRecord> $afterRowsByStaffId
     * @param array<string, StaffMemberRecord>  $staffById
     *
     * @return list<array{staffId: string, dayOfWeek: int}>
     */
    private function computeChangedCells(
        array $beforeRowsByStaffId,
        array $afterRowsByStaffId,
        array $staffById,
        AuthenticatedActorInterface $actor,
    ): array {
        $changed = [];
        foreach ($staffById as $staffKey => $staff) {
            if (!$this->policy->canEditStaffRow($actor, $staff)) {
                continue;
            }
            $beforeRow = $beforeRowsByStaffId[$staffKey] ?? null;
            $afterRow = $afterRowsByStaffId[$staffKey] ?? null;
            for ($day = 1; $day <= 7; ++$day) {
                $beforeSig = $this->cellCanonicalSignature($beforeRow?->days[$day] ?? null);
                $afterSig = $this->cellCanonicalSignature($afterRow?->days[$day] ?? null);
                if ($beforeSig !== $afterSig) {
                    $changed[] = [
                        'staffId' => $staffKey,
                        'dayOfWeek' => $day,
                    ];
                }
            }
        }

        return $changed;
    }

    private function cellCanonicalSignature(?DayEntryRecord $entry): string
    {
        if ($entry === null) {
            return '';
        }

        $b1 = $entry->block1 !== null
            ? sprintf('%02d:%02d-%02d:%02d', $entry->block1->startHour, $entry->block1->startMinute, $entry->block1->endHour, $entry->block1->endMinute)
            : '';
        $b2 = $entry->block2 !== null
            ? sprintf('%02d:%02d-%02d:%02d', $entry->block2->startHour, $entry->block2->startMinute, $entry->block2->endHour, $entry->block2->endMinute)
            : '';
        $extra = [];
        foreach ($entry->additionalBlocks as $block) {
            $extra[] = sprintf('%02d:%02d-%02d:%02d', $block->startHour, $block->startMinute, $block->endHour, $block->endMinute);
        }

        return implode('|', [
            $b1,
            $b2,
            implode(',', $extra),
            $entry->dayNote ?? '',
            $entry->isFlextimeDay ? '1' : '0',
            $entry->flextimeLabel,
            $entry->planningState->value,
        ]);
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

            $isUnchangedFromExisting = $existingDay !== null
                && $existingDay->block1 == $block1
                && $existingDay->block2 == $block2
                && $existingDay->additionalBlocks == $additionalBlocks
                && $existingDay->dayNote === $dayNote
                && $existingDay->dayEvents == $dayEvents
                && $existingDay->manualBreakCorrectionMinutes === $manualBreak
                && $existingDay->weeklyHoursOverride === $weeklyHoursOverride
                && $existingDay->isFlextimeDay === $isFlextimeDay
                && $existingDay->flextimeLabel === $flextimeLabel;

            $parsedPlanningStatus = $dayInput?->planningStatus !== null
                ? PlanningCellState::tryFrom($dayInput->planningStatus)
                : null;
            $planningState = PlanningCellState::Manual;
            if ($parsedPlanningStatus === PlanningCellState::Pinned) {
                $planningState = PlanningCellState::Pinned;
            } elseif ($parsedPlanningStatus === PlanningCellState::Manual) {
                $planningState = PlanningCellState::Manual;
            } elseif ($parsedPlanningStatus === PlanningCellState::Auto) {
                if ($existingDay !== null) {
                    if ($isUnchangedFromExisting) {
                        $planningState = PlanningCellState::Auto;
                    } elseif ($dayInput->autoGenerated === true) {
                        $planningState = PlanningCellState::Auto;
                    } else {
                        $planningState = PlanningCellState::Manual;
                    }
                } else {
                    $planningState = $dayInput->autoGenerated === true
                        ? PlanningCellState::Auto
                        : PlanningCellState::Manual;
                }
            } elseif ($dayInput?->autoGenerated === true) {
                $planningState = PlanningCellState::Auto;
            } elseif ($dayInput?->autoGenerated === null && $existingDay !== null && $isUnchangedFromExisting) {
                $planningState = $existingDay->planningState;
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
                    autoGenerated: $planningState === PlanningCellState::Auto,
                    isFlextimeDay: $isFlextimeDay,
                    flextimeLabel: $flextimeLabel,
                    planningState: $planningState,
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

    /**
     * Builds a read-only proxy StaffMemberRecord for incoming seconded staff so AutoScheduleSolver
     * counts their pinned shifts toward coverage while treating all unpopulated days as inactive.
     *
     * @param list<StaffSecondmentRecord>       $secondments
     * @param list<\DateTimeImmutable>          $allDays
     * @param array<int, DayEntryRecord>        $populatedDays
     * @param array<string, ?WorkspaceSnapshot> $sourceSnapshotsByFacilityId
     */
    private function resolveIncomingSolverProxy(
        array $secondments,
        int $planningYear,
        array $allDays,
        array $populatedDays,
        array &$sourceSnapshotsByFacilityId,
    ): StaffMemberRecord {
        $firstSec = $secondments[0];
        $sourceStaffId = StaffId::fromString($firstSec->staffId);
        $sourceFacilityId = FacilityId::fromString($firstSec->sourceFacilityId);
        $targetAreaId = $firstSec->targetAreaId !== null ? AreaId::fromString($firstSec->targetAreaId) : null;

        if (!array_key_exists($firstSec->sourceFacilityId, $sourceSnapshotsByFacilityId)) {
            $loaded = $this->workspaceRepository->load($sourceFacilityId, $planningYear);
            if ($loaded === null) {
                $sourceFac = $this->facilityDirectory->findSummaryById($sourceFacilityId);
                if ($sourceFac !== null) {
                    $loaded = $this->workspaceRepository->load($sourceFacilityId, $sourceFac->planningYear);
                }
            }
            $sourceSnapshotsByFacilityId[$firstSec->sourceFacilityId] = $loaded;
        }

        $sourceStaff = null;
        $sourceSnap = $sourceSnapshotsByFacilityId[$firstSec->sourceFacilityId];
        if ($sourceSnap !== null) {
            foreach ($sourceSnap->staffMembers as $member) {
                if ($member->id->equals($sourceStaffId)) {
                    $sourceStaff = $member;
                    break;
                }
            }
        }

        $inactiveDays = [];
        for ($day = 1; $day <= 7; ++$day) {
            $isoDate = $allDays[$day - 1]->format('Y-m-d');
            $covered = false;
            foreach ($secondments as $sec) {
                if ($sec->coversDate($isoDate)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered || !isset($populatedDays[$day])) {
                $inactiveDays[] = new InactivePeriodRecord(
                    type: InactivePeriodType::Deaktiviert,
                    fromDate: $isoDate,
                    toDate: $isoDate,
                    note: 'Abordnung-ReadOnly',
                );
            }
        }

        if ($sourceStaff !== null) {
            return new StaffMemberRecord(
                id: $sourceStaff->id,
                displayName: $sourceStaff->displayName,
                personnelNumber: null,
                areaId: $targetAreaId,
                isMinor: $sourceStaff->isMinor,
                weeklyWorkDays: $sourceStaff->weeklyWorkDays,
                weeklyHours: $sourceStaff->weeklyHours,
                annualLeaveDays: 0.0,
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: 0.0,
                regenerationDays: 0.0,
                sortOrder: 9999,
                isActive: true,
                qualification: $sourceStaff->qualification,
                isKeyHolder: $sourceStaff->isKeyHolder,
                secondaryAreaIds: [],
                shortName: $sourceStaff->shortName,
                birthDate: $sourceStaff->birthDate,
                educationStatus: $sourceStaff->educationStatus,
                countsAsQualifiedSpecialist: $sourceStaff->countsAsQualifiedSpecialist,
                inactivePeriods: $inactiveDays,
                qualifications: $sourceStaff->qualifications,
            );
        }

        return new StaffMemberRecord(
            id: $sourceStaffId,
            displayName: 'Abgeordnete Fachkraft',
            personnelNumber: null,
            areaId: $targetAreaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 0.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 9999,
            isActive: true,
            inactivePeriods: $inactiveDays,
        );
    }
}
