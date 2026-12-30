<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SaveWeekSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningCellState;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekScopedWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\ShiftPlanning\Application\MultiYearScheduleWorkspaceResolver;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleConflictException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\DailyShiftDraft;
use App\ShiftPlanning\Domain\EmployeeWeekDraft;
use App\ShiftPlanning\Domain\ShiftBlockInput;
use App\ShiftPlanning\Domain\ShiftValidator;

final readonly class SaveWeekScheduleHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private WeekScheduleCalculatorService $calculatorService = new WeekScheduleCalculatorService(),
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
        private ?IdGeneratorInterface $idGenerator = null,
        private DayEventInputParser $dayEventParser = new DayEventInputParser(),
        private ShiftValidator $shiftValidator = new ShiftValidator(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?WeekScopedWorkspaceRepositoryInterface $weekScopedRepository = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(SaveWeekScheduleCommand $command): SaveWeekScheduleResult
    {
        $isoWeek = new IsoWeek($command->year, $command->weekNumber);

        if (!$this->policy->canEditAny($command->actor)) {
            throw new ScheduleAccessDeniedException('Keine Bearbeitungsberechtigung fuer den Wochenplan.');
        }

        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($command->facilityId);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($command->facilityId);
        $currentCalendarYear = $this->clock !== null ? (int) $this->clock->now()->format('Y') : $command->year;
        $resolver = new MultiYearScheduleWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $resolved = $resolver->resolveForWeek($facility, $areas, $isoWeek, $currentCalendarYear);
        if ($resolved === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($command->facilityId, $command->year);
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
        /** @var array<string, StaffMemberRecord> $secondedInStaffById */
        $secondedInStaffById = [];

        if ($this->secondmentLookup !== null) {
            foreach ($this->secondmentLookup->findActiveForSourceFacilityInRange($facility->id, $weekFromIso, $weekToIso) as $sec) {
                $outgoingSecondmentsByStaff[$sec->staffId][] = $sec;
            }

            /** @var array<string, ?WorkspaceSnapshot> $sourceSnapshotsByFacilityId */
            $sourceSnapshotsByFacilityId = [];
            foreach ($this->secondmentLookup->findActiveForTargetFacilityInRange($facility->id, $weekFromIso, $weekToIso) as $sec) {
                if (isset($staffById[$sec->staffId])) {
                    continue;
                }
                $incomingSecondmentsByStaff[$sec->staffId][] = $sec;
                $secondedInStaffById[$sec->staffId] ??= $this->resolveSecondedInStaffProxy($sec, $command->year, $sourceSnapshotsByFacilityId);
            }
        }

        $existingWeek = null;
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber === $command->weekNumber) {
                $existingWeek = $weekRecord;
                break;
            }
        }

        if ($command->expectedServerRevision !== null && trim($command->expectedServerRevision) !== '') {
            $currentServerRevision = $this->calculatorService->computeWeekRevision($isoWeek, $existingWeek);
            if (trim($command->expectedServerRevision) !== $currentServerRevision) {
                throw new ScheduleConflictException('Dieser Wochenplan wurde zwischenzeitlich von jemand anderem geaendert. Bitte laden Sie die Seite neu, bevor Sie speichern.');
            }
        }

        $existingNotices = $existingWeek->facilityDayNotices ?? [];
        $updatedNotices = $existingNotices;

        if ($command->facilityDayNotices !== null) {
            $normalizedNotices = $this->normalizeFacilityNotices($command->facilityDayNotices);
            if ($normalizedNotices !== $existingNotices && !$this->policy->canEditFacilityNotices($command->actor)) {
                throw new ScheduleAccessDeniedException('Keine Berechtigung zum Aendern einrichtungsweiter Tagesinfos.');
            }

            if ($this->policy->canEditFacilityNotices($command->actor)) {
                $updatedNotices = $normalizedNotices;
            }
        }

        /** @var array<string, EmployeeWeekRecord> $originalRowsByStaffId */
        $originalRowsByStaffId = [];
        /** @var array<string, EmployeeWeekRecord> $updatedRowsByStaffId */
        $updatedRowsByStaffId = [];
        if ($existingWeek !== null) {
            foreach ($existingWeek->employeeRows as $existingRow) {
                $originalRowsByStaffId[$existingRow->staffId->toString()] = $existingRow;
                $updatedRowsByStaffId[$existingRow->staffId->toString()] = $existingRow;
            }
        }

        $canEditOvertime = $this->policy->canEditOvertimeCorrections($command->actor);
        /** @var array<string, true> $validAreaIdSet */
        $validAreaIdSet = [];
        foreach ($areas as $area) {
            $validAreaIdSet[$area->id->toString()] = true;
        }
        foreach ($snapshot->areas as $area) {
            $validAreaIdSet[$area->id->toString()] = true;
        }

        $automationConfig = $snapshot->automationConfig ?? AutomationConfigRecord::empty();
        /** @var array<string, DayEventTemplateRecord> $templatesById */
        $templatesById = [];
        foreach ($automationConfig->effectiveDayEventTemplates() as $template) {
            $templatesById[$template->id] = $template;
        }

        foreach ($command->employeeRows as $rowInput) {
            $staffIdString = $rowInput->staffId->toString();
            $isSecondedInRow = false;
            $staff = $staffById[$staffIdString] ?? null;
            if ($staff === null && isset($secondedInStaffById[$staffIdString])) {
                $staff = $secondedInStaffById[$staffIdString];
                $isSecondedInRow = true;
            }

            if ($staff === null) {
                throw new ScheduleInputValidationException(sprintf('Unbekannter Mitarbeiter "%s".', $staffIdString));
            }

            if (!$this->policy->canEditStaffRow($command->actor, $staff)) {
                throw new ScheduleAccessDeniedException(sprintf('Keine Bearbeitungsberechtigung fuer "%s" in diesem Bereich.', $staff->displayName));
            }

            if (!$isSecondedInRow && isset($outgoingSecondmentsByStaff[$staffIdString])) {
                $this->assertNoShiftOnSecondedOutDays(
                    input: $rowInput,
                    employeeName: $staff->displayName,
                    allDays: $allDays,
                    outgoingSecondments: $outgoingSecondmentsByStaff[$staffIdString],
                );
            }

            if ($isSecondedInRow) {
                $this->assertNoEntriesOutsideSecondmentRange(
                    input: $rowInput,
                    employeeName: $staff->displayName,
                    allDays: $allDays,
                    incomingSecondments: $incomingSecondmentsByStaff[$staffIdString] ?? [],
                );
            }

            $existingRow = $updatedRowsByStaffId[$staffIdString] ?? null;
            $isOwnRow = $this->policy->isOwnStaffRow($command->actor, $staff);
            $canViewPrivateNote = $this->policy->canViewEventPrivateNote($command->actor, $isOwnRow);

            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $staff->id) ?? false;
            if (
                $requiresLeadApproval
                && !$this->leadApprovalPolicy->canActorApproveFacilityLeadRequest($command->actor, $facility->id)
            ) {
                $this->assertNoRestrictedLeadDirectScheduleChanges(
                    input: $rowInput,
                    existingRow: $existingRow,
                    effectiveScheduleCatalog: $facility->effectiveScheduleCodeCatalog($snapshot->scheduleCodeTemplates),
                    canEditOvertime: $canEditOvertime,
                );
            }

            $newRecord = $this->buildEmployeeWeekRecord(
                input: $rowInput,
                existingRow: $existingRow,
                employeeName: $staff->displayName,
                canEditOvertime: $canEditOvertime,
                canViewPrivateNote: $canViewPrivateNote,
                actorDisplayName: $command->actor->getDisplayName(),
                templatesById: $templatesById,
                validAreaIdSet: $validAreaIdSet,
            );

            if (!$isSecondedInRow) {
                $this->assertNoEntriesOutsideEmploymentRange(
                    newRecord: $newRecord,
                    existingRow: $existingRow,
                    staff: $staff,
                    allDays: $allDays,
                );
            }

            if ($newRecord === null) {
                unset($updatedRowsByStaffId[$staffIdString]);
            } else {
                $updatedRowsByStaffId[$staffIdString] = $newRecord;
            }
        }

        /** @var list<WeekScheduleRecord> $updatedWeeks */
        $updatedWeeks = [];
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber !== $command->weekNumber) {
                $updatedWeeks[] = $weekRecord;
            }
        }

        // Strictly save into the working draft only, preserving any existing published snapshot.
        // Never dispatches employee notifications or emails; release happens exclusively via PublishWeekScheduleHandler.
        $updatedWeekRecord = $existingWeek !== null
            ? $existingWeek->withDraftContent(
                facilityDayNotices: $updatedNotices,
                employeeRows: array_values($updatedRowsByStaffId),
            )
            : new WeekScheduleRecord(
                weekNumber: $command->weekNumber,
                facilityDayNotices: $updatedNotices,
                employeeRows: array_values($updatedRowsByStaffId),
            );

        $shouldPersistWeek = $updatedNotices !== [] || $updatedRowsByStaffId !== [] || $updatedWeekRecord->isPublished();
        if ($shouldPersistWeek) {
            $updatedWeeks[] = $updatedWeekRecord;
        }

        $updatedSnapshot = $snapshot->withWeeks($updatedWeeks);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        $weekWriter = $this->weekScopedRepository
            ?? $scopedWriter
            ?? ($this->workspaceRepository instanceof WeekScopedWorkspaceRepositoryInterface ? $this->workspaceRepository : null);

        if ($resolved['usedRosterFallback'] && $scopedWriter !== null) {
            $scopedWriter->saveWeekWithRosterFallback(
                facilityId: $command->facilityId,
                planningYear: $command->year,
                week: $updatedWeekRecord,
                shouldPersistWeek: $shouldPersistWeek,
                fallbackStaffMembers: $updatedSnapshot->staffMembers,
                fallbackAutomationConfig: $updatedSnapshot->automationConfig,
            );
        } elseif ($weekWriter !== null && !$resolved['usedRosterFallback']) {
            if ($shouldPersistWeek) {
                $weekWriter->saveWeek($command->facilityId, $command->year, $updatedWeekRecord);
            } else {
                $weekWriter->deleteWeek($command->facilityId, $command->year, $command->weekNumber);
            }
        } else {
            $this->workspaceRepository->save($updatedSnapshot);
        }

        if ($this->signatureChangeNotifier !== null) {
            $this->notifyChangedMonthsAfterScheduleSave(
                facilityId: $facility->id,
                allDays: $allDays,
                existingNotices: $existingNotices,
                updatedNotices: $updatedNotices,
                staffMembers: $snapshot->staffMembers,
                originalRowsByStaffId: $originalRowsByStaffId,
                updatedRowsByStaffId: $updatedRowsByStaffId,
                actor: $command->actor,
                isoWeek: $isoWeek,
            );
        }

        $isDirty = $this->workspaceRepository->isDirty($command->facilityId, $command->year);
        $snapshotsByYear = $resolved['snapshotsByYear'];
        $snapshotsByYear[$command->year] = $updatedSnapshot;

        $view = $this->calculatorService->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $updatedSnapshot,
            isoWeek: $isoWeek,
            actor: $command->actor,
            selectedAreaId: $command->filterAreaId,
            requestedDetailLevel: $command->requestedDetailLevel,
            isDirty: $isDirty,
            snapshotsByYear: $snapshotsByYear,
            availableYears: $resolved['availableYears'],
            requestedShowWeekend: $command->requestedShowWeekend,
            today: $this->clock?->today(),
            now: $this->clock?->now(),
        );

        return new SaveWeekScheduleResult($view, $isDirty);
    }

    /**
     * @param list<\DateTimeImmutable>          $allDays
     * @param array<int, string>                $existingNotices
     * @param array<int, string>                $updatedNotices
     * @param list<StaffMemberRecord>           $staffMembers
     * @param array<string, EmployeeWeekRecord> $originalRowsByStaffId
     * @param array<string, EmployeeWeekRecord> $updatedRowsByStaffId
     */
    private function notifyChangedMonthsAfterScheduleSave(
        FacilityId $facilityId,
        array $allDays,
        array $existingNotices,
        array $updatedNotices,
        array $staffMembers,
        array $originalRowsByStaffId,
        array $updatedRowsByStaffId,
        AuthenticatedActorInterface $actor,
        IsoWeek $isoWeek,
    ): void {
        if ($this->signatureChangeNotifier === null) {
            return;
        }

        /** @var array<string, true> $notifiedPairs */
        $notifiedPairs = [];

        $allStaffIds = array_unique(array_merge(
            array_keys($originalRowsByStaffId),
            array_keys($updatedRowsByStaffId),
        ));

        foreach ($allStaffIds as $staffIdString) {
            $oldRow = $originalRowsByStaffId[$staffIdString] ?? null;
            $newRow = $updatedRowsByStaffId[$staffIdString] ?? null;
            if (serialize($oldRow) === serialize($newRow)) {
                continue;
            }

            $overrideChanged = $oldRow?->weeklyWorkDaysOverride !== $newRow?->weeklyWorkDaysOverride;
            /** @var array<string, array{0: int, 1: int}> $affectedMonths */
            $affectedMonths = [];

            foreach ($allDays as $dayDate) {
                $dayOfWeek = (int) $dayDate->format('N');
                $oldDay = $oldRow?->days[$dayOfWeek] ?? null;
                $newDay = $newRow?->days[$dayOfWeek] ?? null;
                if ($overrideChanged || serialize($oldDay) !== serialize($newDay)) {
                    $y = (int) $dayDate->format('Y');
                    $m = (int) $dayDate->format('n');
                    $affectedMonths[sprintf('%04d-%02d', $y, $m)] = [$y, $m];
                }
            }

            if ($affectedMonths === []) {
                continue;
            }

            $staffId = StaffId::fromString($staffIdString);
            foreach ($affectedMonths as $ymKey => [$year, $month]) {
                $pairKey = $staffIdString.':'.$ymKey;
                if (isset($notifiedPairs[$pairKey])) {
                    continue;
                }
                $notifiedPairs[$pairKey] = true;

                $this->signatureChangeNotifier->notifyMonthDataChanged(
                    facilityId: $facilityId,
                    staffId: $staffId,
                    year: $year,
                    month: $month,
                    source: 'shift_planning.save_week_schedule',
                    actor: $actor,
                    metadata: [
                        'iso_year' => $isoWeek->year,
                        'iso_week' => $isoWeek->week,
                    ],
                );
            }
        }

        // M-01: Notify all active/affected staff when facility-wide day notices (e.g. Feiertag / Frei) change.
        if ($existingNotices !== $updatedNotices) {
            /** @var array<string, array{0: int, 1: int}> $noticeChangedMonths */
            $noticeChangedMonths = [];
            foreach ($allDays as $dayDate) {
                $dayOfWeek = (int) $dayDate->format('N');
                if (($existingNotices[$dayOfWeek] ?? null) !== ($updatedNotices[$dayOfWeek] ?? null)) {
                    $y = (int) $dayDate->format('Y');
                    $m = (int) $dayDate->format('n');
                    $noticeChangedMonths[sprintf('%04d-%02d', $y, $m)] = [$y, $m];
                }
            }

            if ($noticeChangedMonths !== []) {
                /** @var array<string, StaffId> $staffToNotify */
                $staffToNotify = [];
                foreach ($staffMembers as $member) {
                    if ($member->isActive) {
                        $staffToNotify[$member->id->toString()] = $member->id;
                    }
                }
                foreach ($allStaffIds as $staffIdString) {
                    $staffToNotify[$staffIdString] ??= StaffId::fromString($staffIdString);
                }

                foreach ($staffToNotify as $staffIdString => $staffId) {
                    foreach ($noticeChangedMonths as $ymKey => [$year, $month]) {
                        $pairKey = $staffIdString.':'.$ymKey;
                        if (isset($notifiedPairs[$pairKey])) {
                            continue;
                        }
                        $notifiedPairs[$pairKey] = true;

                        $this->signatureChangeNotifier->notifyMonthDataChanged(
                            facilityId: $facilityId,
                            staffId: $staffId,
                            year: $year,
                            month: $month,
                            source: 'shift_planning.save_week_schedule',
                            actor: $actor,
                            metadata: [
                                'iso_year' => $isoWeek->year,
                                'iso_week' => $isoWeek->week,
                                'facility_day_notice_changed' => true,
                            ],
                        );
                    }
                }
            }
        }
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

    /**
     * @param array<string, DayEventTemplateRecord> $templatesById
     * @param array<string, true>                   $validAreaIdSet
     */
    private function buildEmployeeWeekRecord(
        EmployeeWeekInput $input,
        ?EmployeeWeekRecord $existingRow,
        string $employeeName,
        bool $canEditOvertime,
        bool $canViewPrivateNote,
        string $actorDisplayName,
        array $templatesById,
        array $validAreaIdSet,
    ): ?EmployeeWeekRecord {
        if ($input->weeklyWorkDaysOverride !== null && ($input->weeklyWorkDaysOverride < 1 || $input->weeklyWorkDaysOverride > 5)) {
            throw new ScheduleInputValidationException(sprintf('%s: Wochenarbeitstage muessen zwischen 1 und 5 liegen.', $employeeName));
        }

        /** @var array<int, DayEntryRecord> $days */
        $days = [];
        /** @var list<DailyShiftDraft> $actualDraftDays */
        $actualDraftDays = [];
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

            $actualBlock1 = $dayInput !== null
                ? $this->parseCompleteBlock($dayInput->actualBlock1Start, $dayInput->actualBlock1End, $employeeName, $day, 1, 'Ist-Korrektur ')
                : null;
            $actualBlock2 = $dayInput !== null
                ? $this->parseCompleteBlock($dayInput->actualBlock2Start, $dayInput->actualBlock2End, $employeeName, $day, 2, 'Ist-Korrektur ')
                : null;

            /** @var list<ShiftBlockRecord> $actualAdditionalBlocks */
            $actualAdditionalBlocks = [];
            if ($dayInput !== null) {
                foreach ($dayInput->actualAdditionalBlocks as $extraIdx => $extraPair) {
                    $parsedExtra = $this->parseCompleteBlock($extraPair['start'], $extraPair['end'], $employeeName, $day, $extraIdx + 3, 'Ist-Korrektur ');
                    if ($parsedExtra !== null) {
                        $actualAdditionalBlocks[] = $parsedExtra;
                    }
                }
            }

            if (($actualBlock2 !== null || $actualAdditionalBlocks !== []) && $actualBlock1 === null) {
                throw new ScheduleInputValidationException(sprintf('%s, Tag %d: Fuer weitere Ist-Korrektur-Bloecke muss zuerst Ist-Korrektur Block 1 angegeben werden.', $employeeName, $day));
            }

            $actualDraftDays[] = new DailyShiftDraft(
                actualFirstBlock: $this->blockRecordToInput($actualBlock1),
                actualSecondBlock: $this->blockRecordToInput($actualBlock2),
                actualAdditionalBlocks: array_map(
                    fn (ShiftBlockRecord $record): ShiftBlockInput => $this->blockRecordToInput($record) ?? new ShiftBlockInput(),
                    $actualAdditionalBlocks,
                ),
            );

            $actualBreakCorrection = $actualBlock1 !== null ? $dayInput->actualBreakCorrectionMinutes : null;
            if ($actualBreakCorrection !== null && ($actualBreakCorrection < -480 || $actualBreakCorrection > 480)) {
                throw new ScheduleInputValidationException(sprintf('%s, Tag %d: Ist-Pausenkorrektur muss zwischen -480 und 480 Minuten liegen.', $employeeName, $day));
            }

            $rawActualReason = $actualBlock1 !== null ? $dayInput->actualCorrectionReason : null;
            $actualReason = ($rawActualReason !== null && trim($rawActualReason) !== '') ? trim($rawActualReason) : null;

            $actualRecordedBy = null;
            if ($actualBlock1 !== null) {
                $actualUnchanged = $existingDay !== null
                    && $existingDay->actualBlock1 == $actualBlock1
                    && $existingDay->actualBlock2 == $actualBlock2
                    && $existingDay->actualAdditionalBlocks == $actualAdditionalBlocks
                    && $existingDay->actualBreakCorrectionMinutes === $actualBreakCorrection
                    && $existingDay->actualCorrectionReason === $actualReason;
                $actualRecordedBy = ($actualUnchanged && $existingDay->actualRecordedByDisplayName !== null)
                    ? $existingDay->actualRecordedByDisplayName
                    : $actorDisplayName;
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
            if ($dayInput !== null && $dayInput->hasTimesheetRemarkOverride) {
                $trimmedRemarkOverride = $dayInput->timesheetRemarkOverride !== null ? trim($dayInput->timesheetRemarkOverride) : null;
                $timesheetRemarkOverride = $trimmedRemarkOverride === '' ? null : $trimmedRemarkOverride;
            } else {
                $timesheetRemarkOverride = $existingDay?->timesheetRemarkOverride;
            }
            $employeeTimesheetNote = $existingDay?->employeeTimesheetNote;

            if ($dayInput !== null && $dayInput->dayEvents !== null) {
                $dayEvents = $this->dayEventParser->parseList(
                    inputs: $dayInput->dayEvents,
                    existingEvents: $existingDay->dayEvents ?? [],
                    templatesById: $templatesById,
                    validAreaIdSet: $validAreaIdSet,
                    employeeName: $employeeName,
                    dayOfWeek: $day,
                    canViewPrivateNote: $canViewPrivateNote,
                    actorDisplayName: $actorDisplayName,
                    idFactory: fn (): string => $this->generateEventId(),
                );
            } else {
                $dayEvents = $existingDay->dayEvents ?? [];
            }

            $isFlextimeDay = $dayInput->isFlextimeDay ?? ($existingDay->isFlextimeDay ?? false);
            $flextimeLabel = $isFlextimeDay
                ? trim($dayInput->flextimeLabel ?? ($existingDay->flextimeLabel ?? ''))
                : '';

            $isEmptyDay = $block1 === null
                && $block2 === null
                && $additionalBlocks === []
                && $actualBlock1 === null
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

            $planningState = $this->resolvePlanningState(
                existingDay: $existingDay,
                incomingStatus: $dayInput?->planningStatus,
                incomingFlag: $dayInput?->autoGenerated,
                block1: $block1,
                block2: $block2,
                additionalBlocks: $additionalBlocks,
                dayNote: $dayNote,
                dayEvents: $dayEvents,
                manualBreak: $manualBreak,
                weeklyHoursOverride: $weeklyHoursOverride,
                isFlextimeDay: $isFlextimeDay,
                flextimeLabel: $flextimeLabel,
            );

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
                    actualBlock1: $actualBlock1,
                    actualBlock2: $actualBlock2,
                    actualBreakCorrectionMinutes: $actualBreakCorrection,
                    actualCorrectionReason: $actualReason,
                    actualRecordedByDisplayName: $actualRecordedBy,
                    dayEvents: $dayEvents,
                    additionalBlocks: $additionalBlocks,
                    actualAdditionalBlocks: $actualAdditionalBlocks,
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

        $actualValidation = $this->shiftValidator->validate(
            draft: new EmployeeWeekDraft($employeeName, $actualDraftDays),
            knownEmployeeNames: [$employeeName],
            checkRestPeriods: false,
            checkLegalLimits: false,
        );
        if (!$actualValidation->isValid()) {
            throw new ScheduleInputValidationException(sprintf('%s: %s', $employeeName, $actualValidation->errors[0]->message));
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

    private function blockRecordToInput(?ShiftBlockRecord $record): ?ShiftBlockInput
    {
        if ($record === null) {
            return null;
        }

        return new ShiftBlockInput(
            start: new TimeOfDay($record->startHour, $record->startMinute),
            end: new TimeOfDay($record->endHour, $record->endMinute),
        );
    }

    private function parseCompleteBlock(
        ?string $start,
        ?string $end,
        string $employeeName,
        int $dayOfWeek,
        int $blockNumber,
        string $prefix = '',
    ): ?ShiftBlockRecord {
        try {
            $blockInput = ShiftBlockInput::fromStrings($start, $end);
        } catch (\InvalidArgumentException $exception) {
            throw new ScheduleInputValidationException(sprintf('%s, Tag %d, %sBlock %d: Ungueltige Zeitangabe (%s).', $employeeName, $dayOfWeek, $prefix, $blockNumber, $exception->getMessage()), previous: $exception);
        }

        if ($blockInput->isEmpty()) {
            return null;
        }

        if ($blockInput->isIncomplete() || $blockInput->start === null || $blockInput->end === null) {
            throw new ScheduleInputValidationException(sprintf('%s, Tag %d, %sBlock %d: Start- und Endzeit muessen zusammen angegeben werden.', $employeeName, $dayOfWeek, $prefix, $blockNumber));
        }

        return new ShiftBlockRecord(
            startHour: $blockInput->start->hour,
            startMinute: $blockInput->start->minute,
            endHour: $blockInput->end->hour,
            endMinute: $blockInput->end->minute,
        );
    }

    /**
     * Rejects newly added or modified entries strictly before entryDate or strictly after exitDate.
     * Empty payloads and clearing or keeping unchanged legacy entries are allowed so planners
     * are never blocked when cleaning up pre-existing data.
     *
     * @param list<\DateTimeImmutable> $allDays
     */
    private function assertNoEntriesOutsideEmploymentRange(
        ?EmployeeWeekRecord $newRecord,
        ?EmployeeWeekRecord $existingRow,
        StaffMemberRecord $staff,
        array $allDays,
    ): void {
        if ($staff->entryDate === null && $staff->exitDate === null) {
            return;
        }

        for ($day = 1; $day <= 7; ++$day) {
            $newDay = $newRecord?->days[$day] ?? null;
            if ($newDay === null) {
                continue;
            }

            $dateObj = $allDays[$day - 1];
            $dateIso = $dateObj->format('Y-m-d');
            $isBeforeEntry = $staff->entryDate !== null && $dateIso < $staff->entryDate;
            $isAfterExit = $staff->exitDate !== null && $dateIso > $staff->exitDate;
            if (!$isBeforeEntry && !$isAfterExit) {
                continue;
            }

            $existingDay = $existingRow?->days[$day] ?? null;
            if ($existingDay !== null && $this->hasIdenticalDayEntryContent($newDay, $existingDay)) {
                continue;
            }

            if ($isBeforeEntry) {
                $entryDateObj = \DateTimeImmutable::createFromFormat('Y-m-d', $staff->entryDate);
                $entryDateLabel = $entryDateObj !== false ? $entryDateObj->format('d.m.Y') : $staff->entryDate;

                throw new ScheduleInputValidationException(sprintf('%s: Am %s liegt der Tag vor dem Eintrittsdatum (%s) - eine Buchung ist nicht zulaessig.', $staff->displayName, $dateObj->format('d.m.Y'), $entryDateLabel));
            }

            $exitDateStr = (string) $staff->exitDate;
            $exitDateObj = \DateTimeImmutable::createFromFormat('Y-m-d', $exitDateStr);
            $exitDateLabel = $exitDateObj !== false ? $exitDateObj->format('d.m.Y') : $exitDateStr;

            throw new ScheduleInputValidationException(sprintf('%s: Am %s liegt der Tag nach dem Austrittsdatum (%s) - eine Buchung ist nicht zulaessig.', $staff->displayName, $dateObj->format('d.m.Y'), $exitDateLabel));
        }
    }

    private function hasIdenticalDayEntryContent(DayEntryRecord $left, DayEntryRecord $right): bool
    {
        if (
            !$this->areShiftBlocksEqual($left->block1, $right->block1)
            || !$this->areShiftBlocksEqual($left->block2, $right->block2)
            || !$this->areShiftBlockListsEqual($left->additionalBlocks, $right->additionalBlocks)
            || !$this->areShiftBlocksEqual($left->actualBlock1, $right->actualBlock1)
            || !$this->areShiftBlocksEqual($left->actualBlock2, $right->actualBlock2)
            || !$this->areShiftBlockListsEqual($left->actualAdditionalBlocks, $right->actualAdditionalBlocks)
            || $left->dayNote !== $right->dayNote
            || $left->manualBreakCorrectionMinutes !== $right->manualBreakCorrectionMinutes
            || abs($left->manualOvertimeCorrectionDecimal - $right->manualOvertimeCorrectionDecimal) > 0.0001
            || $left->manualOvertimeCorrectionMinutes !== $right->manualOvertimeCorrectionMinutes
            || $left->weeklyHoursOverride !== $right->weeklyHoursOverride
            || $left->timesheetRemarkOverride !== $right->timesheetRemarkOverride
            || $left->actualBreakCorrectionMinutes !== $right->actualBreakCorrectionMinutes
            || $left->actualCorrectionReason !== $right->actualCorrectionReason
            || $left->isFlextimeDay !== $right->isFlextimeDay
            || $left->flextimeLabel !== $right->flextimeLabel
        ) {
            return false;
        }

        if (count($left->dayEvents) !== count($right->dayEvents)) {
            return false;
        }

        foreach ($left->dayEvents as $idx => $leftEvent) {
            $rightEvent = $right->dayEvents[$idx];
            if (
                $leftEvent->id !== $rightEvent->id
                || $leftEvent->templateId !== $rightEvent->templateId
                || $leftEvent->code !== $rightEvent->code
                || $leftEvent->title !== $rightEvent->title
                || $leftEvent->startHour !== $rightEvent->startHour
                || $leftEvent->startMinute !== $rightEvent->startMinute
                || $leftEvent->endHour !== $rightEvent->endHour
                || $leftEvent->endMinute !== $rightEvent->endMinute
                || $leftEvent->countsInGroupCoverage !== $rightEvent->countsInGroupCoverage
                || $leftEvent->targetAreaId?->toString() !== $rightEvent->targetAreaId?->toString()
                || $leftEvent->note !== $rightEvent->note
                || $leftEvent->privateNote !== $rightEvent->privateNote
                || $leftEvent->enteredByEmployee !== $rightEvent->enteredByEmployee
            ) {
                return false;
            }
        }

        return true;
    }

    private function areShiftBlocksEqual(?ShiftBlockRecord $left, ?ShiftBlockRecord $right): bool
    {
        if ($left === null && $right === null) {
            return true;
        }
        if ($left === null || $right === null) {
            return false;
        }

        return $left->startHour === $right->startHour
            && $left->startMinute === $right->startMinute
            && $left->endHour === $right->endHour
            && $left->endMinute === $right->endMinute;
    }

    /**
     * @param list<ShiftBlockRecord> $left
     * @param list<ShiftBlockRecord> $right
     */
    private function areShiftBlockListsEqual(array $left, array $right): bool
    {
        if (count($left) !== count($right)) {
            return false;
        }

        foreach ($left as $idx => $leftBlock) {
            if (!$this->areShiftBlocksEqual($leftBlock, $right[$idx])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<\DateTimeImmutable>    $allDays
     * @param list<StaffSecondmentRecord> $outgoingSecondments
     */
    private function assertNoShiftOnSecondedOutDays(
        EmployeeWeekInput $input,
        string $employeeName,
        array $allDays,
        array $outgoingSecondments,
    ): void {
        for ($day = 1; $day <= 7; ++$day) {
            $dayInput = $input->days[$day] ?? null;
            if ($dayInput === null) {
                continue;
            }

            $dateObj = $allDays[$day - 1];
            $dateIso = $dateObj->format('Y-m-d');

            $isSeconded = false;
            foreach ($outgoingSecondments as $sec) {
                if ($sec->coversDate($dateIso)) {
                    $isSeconded = true;
                    break;
                }
            }

            if (!$isSeconded) {
                continue;
            }

            if ($this->hasWorkingShiftInDayInput($dayInput)) {
                throw new ScheduleInputValidationException(sprintf('%s: Am %s besteht eine aktive Abordnung in eine andere Einrichtung - Schichten duerfen in der Stamm-Einrichtung nicht doppelt gebucht werden.', $employeeName, $dateObj->format('d.m.Y')));
            }
        }
    }

    /**
     * @param list<\DateTimeImmutable>    $allDays
     * @param list<StaffSecondmentRecord> $incomingSecondments
     */
    private function assertNoEntriesOutsideSecondmentRange(
        EmployeeWeekInput $input,
        string $employeeName,
        array $allDays,
        array $incomingSecondments,
    ): void {
        for ($day = 1; $day <= 7; ++$day) {
            $dayInput = $input->days[$day] ?? null;
            if ($dayInput === null) {
                continue;
            }

            $dateObj = $allDays[$day - 1];
            $dateIso = $dateObj->format('Y-m-d');

            $isCovered = false;
            foreach ($incomingSecondments as $sec) {
                if ($sec->coversDate($dateIso)) {
                    $isCovered = true;
                    break;
                }
            }

            if ($isCovered) {
                continue;
            }

            $hasNote = $dayInput->dayNote !== null && trim($dayInput->dayNote) !== '';
            $hasEvents = $dayInput->dayEvents !== null && $dayInput->dayEvents !== [];
            if ($this->hasWorkingShiftInDayInput($dayInput) || $hasNote || $hasEvents) {
                throw new ScheduleInputValidationException(sprintf('%s: Am %s liegt der Tag ausserhalb des Abordnungszeitraums - eine Buchung in dieser Einrichtung ist nicht zulaessig (Doppelbuchungs-Schutz).', $employeeName, $dateObj->format('d.m.Y')));
            }
        }
    }

    private function hasWorkingShiftInDayInput(DayScheduleInput $dayInput): bool
    {
        if (
            ($dayInput->block1Start !== null && trim($dayInput->block1Start) !== '')
            || ($dayInput->block1End !== null && trim($dayInput->block1End) !== '')
            || ($dayInput->block2Start !== null && trim($dayInput->block2Start) !== '')
            || ($dayInput->block2End !== null && trim($dayInput->block2End) !== '')
            || ($dayInput->actualBlock1Start !== null && trim($dayInput->actualBlock1Start) !== '')
            || ($dayInput->actualBlock1End !== null && trim($dayInput->actualBlock1End) !== '')
            || ($dayInput->actualBlock2Start !== null && trim($dayInput->actualBlock2Start) !== '')
            || ($dayInput->actualBlock2End !== null && trim($dayInput->actualBlock2End) !== '')
            || $dayInput->isFlextimeDay === true
        ) {
            return true;
        }

        foreach ($dayInput->additionalBlocks as $extra) {
            if (($extra['start'] !== null && trim($extra['start']) !== '') || ($extra['end'] !== null && trim($extra['end']) !== '')) {
                return true;
            }
        }

        foreach ($dayInput->actualAdditionalBlocks as $extra) {
            if (($extra['start'] !== null && trim($extra['start']) !== '') || ($extra['end'] !== null && trim($extra['end']) !== '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, ?WorkspaceSnapshot> $sourceSnapshotsByFacilityId
     */
    private function resolveSecondedInStaffProxy(
        StaffSecondmentRecord $secondment,
        int $planningYear,
        array &$sourceSnapshotsByFacilityId,
    ): StaffMemberRecord {
        $sourceFacilityId = FacilityId::fromString($secondment->sourceFacilityId);
        $sourceStaffId = StaffId::fromString($secondment->staffId);
        $targetAreaId = $secondment->targetAreaId !== null ? AreaId::fromString($secondment->targetAreaId) : null;

        if (!array_key_exists($secondment->sourceFacilityId, $sourceSnapshotsByFacilityId)) {
            $loadedSnapshot = $this->workspaceRepository->load($sourceFacilityId, $planningYear);
            if ($loadedSnapshot === null) {
                $sourceFacility = $this->facilityDirectory->findSummaryById($sourceFacilityId);
                if ($sourceFacility !== null) {
                    $loadedSnapshot = $this->workspaceRepository->load($sourceFacilityId, $sourceFacility->planningYear);
                }
            }
            $sourceSnapshotsByFacilityId[$secondment->sourceFacilityId] = $loadedSnapshot;
        }

        $sourceSnapshot = $sourceSnapshotsByFacilityId[$secondment->sourceFacilityId];

        if ($sourceSnapshot !== null) {
            foreach ($sourceSnapshot->staffMembers as $member) {
                if ($member->id->equals($sourceStaffId)) {
                    return new StaffMemberRecord(
                        id: $member->id,
                        displayName: $member->displayName,
                        personnelNumber: null,
                        areaId: $targetAreaId,
                        isMinor: $member->isMinor,
                        weeklyWorkDays: $member->weeklyWorkDays,
                        weeklyHours: $member->weeklyHours,
                        annualLeaveDays: 0.0,
                        carryoverLeaveDays: 0.0,
                        overtimeCarryoverMinutes: 0,
                        azvDays: 0.0,
                        regenerationDays: 0.0,
                        sortOrder: 9999,
                        isActive: true,
                        qualification: $member->qualification,
                        isKeyHolder: $member->isKeyHolder,
                    );
                }
            }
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
        );
    }

    private function generateEventId(): string
    {
        if ($this->idGenerator !== null) {
            return $this->idGenerator->generateUuidV7();
        }

        return sprintf('evt-%s', bin2hex(random_bytes(8)));
    }

    private function assertNoRestrictedLeadDirectScheduleChanges(
        EmployeeWeekInput $input,
        ?EmployeeWeekRecord $existingRow,
        ScheduleCodeCatalog $effectiveScheduleCatalog,
        bool $canEditOvertime,
    ): void {
        $absenceCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($effectiveScheduleCatalog);

        for ($day = 1; $day <= 7; ++$day) {
            $dayInput = $input->days[$day] ?? null;
            $existingDay = $existingRow?->days[$day] ?? null;

            $existingNote = $existingDay?->dayNote !== null && trim($existingDay->dayNote) !== '' ? trim($existingDay->dayNote) : null;
            $incomingNote = $dayInput?->dayNote !== null && trim($dayInput->dayNote) !== '' ? trim($dayInput->dayNote) : null;

            if ($incomingNote !== $existingNote) {
                if ($this->isRestrictedAbsenceNote($incomingNote, $absenceCatalog, $effectiveScheduleCatalog) || $this->isRestrictedAbsenceNote($existingNote, $absenceCatalog, $effectiveScheduleCatalog)) {
                    throw new ScheduleAccessDeniedException('Bei aktiver Freigabepflicht duerfen eigene Abwesenheitscodes (z. B. Urlaub, AZV, RT, BU, Mehrzeitabbau) nicht direkt im Wochenplan geaendert werden. Bitte stellen Sie stattdessen einen Antrag unter Antraege & Kontingente.');
                }
            }

            if ($canEditOvertime) {
                $existingOvertimeMinutes = $existingDay->manualOvertimeCorrectionMinutes ?? 0;
                $incomingOvertimeMinutes = $dayInput->manualOvertimeCorrectionMinutes ?? 0;
                $existingOvertimeDecimal = $existingDay->manualOvertimeCorrectionDecimal ?? 0.0;
                $incomingOvertimeDecimal = $dayInput->manualOvertimeCorrectionDecimal ?? 0.0;

                if ($incomingOvertimeMinutes !== $existingOvertimeMinutes || abs($incomingOvertimeDecimal - $existingOvertimeDecimal) > 0.0001) {
                    throw new ScheduleAccessDeniedException('Bei aktiver Freigabepflicht duerfen manuelle Mehrzeit-Korrekturen fuer die Einrichtungsleitung nicht selbst direkt im Wochenplan eingetragen werden.');
                }
            }
        }
    }

    private function isRestrictedAbsenceNote(
        ?string $dayNote,
        AbsenceCodeCatalog $absenceCatalog,
        ScheduleCodeCatalog $scheduleCodeCatalog,
    ): bool {
        if ($dayNote === null || $dayNote === '') {
            return false;
        }

        if ($absenceCatalog->isSickLeaveNote($dayNote)) {
            return false;
        }

        if ($absenceCatalog->rollingAccountType($dayNote) !== null) {
            return true;
        }

        if ($absenceCatalog->annualCounterType($dayNote) !== null) {
            return true;
        }

        foreach ($absenceCatalog->splitTokens($dayNote) as $token) {
            $normalized = mb_strtoupper(trim($token), 'UTF-8');
            if (in_array($normalized, ['MZ', 'MEHRZEITABBAU', 'UEBERSTUNDENABBAU', 'UBERSTUNDENABBAU'], true)) {
                return true;
            }

            $customDef = $scheduleCodeCatalog->matchCustomToken($token);
            if ($customDef !== null && $customDef->requestableOnAbsenceHub) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the persisted cell planning state (manual | pinned | auto):
     * - Explicit "pinned" status pins the shift so auto-planning never overwrites it.
     * - Explicit "manual" status marks a planner-edited shift as protected.
     * - Editing content of an existing "auto" shift promotes it to "manual".
     * - Unpinning a "pinned" shift back to "auto" (content unchanged, explicit status "auto")
     *   makes it re-rollable again.
     * - Legacy clients omitting planningStatus continue to work via autoGenerated flag.
     *
     * @param list<ShiftBlockRecord> $additionalBlocks
     * @param list<DayEventRecord>   $dayEvents
     */
    private function resolvePlanningState(
        ?DayEntryRecord $existingDay,
        ?string $incomingStatus,
        ?bool $incomingFlag,
        ?ShiftBlockRecord $block1,
        ?ShiftBlockRecord $block2,
        array $additionalBlocks,
        ?string $dayNote,
        array $dayEvents,
        int $manualBreak,
        ?float $weeklyHoursOverride,
        bool $isFlextimeDay,
        string $flextimeLabel,
    ): PlanningCellState {
        $hasPlannedContent = $block1 !== null
            || $block2 !== null
            || $additionalBlocks !== []
            || $isFlextimeDay
            || $dayNote !== null;

        if (!$hasPlannedContent) {
            return PlanningCellState::Auto;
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

        $parsedIncoming = $incomingStatus !== null ? PlanningCellState::tryFrom($incomingStatus) : null;

        if ($parsedIncoming === PlanningCellState::Pinned) {
            return PlanningCellState::Pinned;
        }

        if ($parsedIncoming === PlanningCellState::Manual) {
            return PlanningCellState::Manual;
        }

        if ($parsedIncoming === PlanningCellState::Auto) {
            if ($existingDay !== null) {
                if ($isUnchangedFromExisting) {
                    return PlanningCellState::Auto;
                }
                if ($incomingFlag === true) {
                    return PlanningCellState::Auto;
                }

                return PlanningCellState::Manual;
            }

            return $incomingFlag === true ? PlanningCellState::Auto : PlanningCellState::Manual;
        }

        // Legacy path without explicit planningStatus
        if ($existingDay !== null) {
            if ($existingDay->planningState === PlanningCellState::Pinned) {
                return $isUnchangedFromExisting ? PlanningCellState::Pinned : PlanningCellState::Manual;
            }
            if ($existingDay->autoGenerated) {
                if ($incomingFlag === false) {
                    return PlanningCellState::Manual;
                }

                return $isUnchangedFromExisting ? PlanningCellState::Auto : PlanningCellState::Manual;
            }

            return PlanningCellState::Manual;
        }

        return $incomingFlag === true ? PlanningCellState::Auto : PlanningCellState::Manual;
    }
}
