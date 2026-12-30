<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounterType;
use App\ShiftPlanning\Domain\RollingAccountType;

final readonly class AbsenceQuotaEvaluator
{
    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    /** @var array<int, string> */
    private const array MONTH_NAMES = [
        1 => 'Januar',
        2 => 'Februar',
        3 => 'Maerz',
        4 => 'April',
        5 => 'Mai',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'August',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Dezember',
    ];

    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        private WorkdayRangeExpander $rangeExpander = new WorkdayRangeExpander(),
    ) {
    }

    /**
     * Evaluates a requested workday list against facility quota rules and existing absences.
     *
     * @param list<WorkdaySlot>           $requestedWorkdays
     * @param list<OccupiedAbsenceRecord> $existingAbsences
     * @param list<QuotaRuleDefinition>   $rules
     */
    public function evaluate(
        array $requestedWorkdays,
        StaffId $requesterStaffId,
        ?AreaId $requesterAreaId,
        ?string $requesterAreaName,
        array $existingAbsences,
        array $rules,
    ): QuotaEvaluationResult {
        $occupancyByDate = $this->indexOccupancyByDate($existingAbsences, excludeStaffId: $requesterStaffId);

        $evaluations = [];
        $conflictMessages = [];

        foreach ($requestedWorkdays as $slot) {
            $dateIso = $slot->dateIso;
            $rule = $this->resolveActiveRuleForDate($dateIso, $rules);

            $dateOccupancy = $occupancyByDate[$dateIso] ?? [];
            $facilityCurrent = count($dateOccupancy);
            $areaCurrent = 0;

            if ($requesterAreaId !== null) {
                foreach ($dateOccupancy as $occupiedAreaId) {
                    if ($occupiedAreaId !== null && $occupiedAreaId->equals($requesterAreaId)) {
                        ++$areaCurrent;
                    }
                }
            }

            if ($rule === null) {
                $evaluations[] = new QuotaDayEvaluation(
                    activeRuleName: null,
                    areaCurrentCount: $areaCurrent,
                    areaMaxAllowed: null,
                    facilityCurrentCount: $facilityCurrent,
                    facilityMaxAllowed: null,
                    isAreaOverQuota: false,
                    isFacilityOverQuota: false,
                );

                continue;
            }

            $isAreaOver = $requesterAreaId !== null && ($areaCurrent + 1) > $rule->maxPerArea;
            $isFacilityOver = ($facilityCurrent + 1) > $rule->maxPerFacility;
            $isOver = $isAreaOver || $isFacilityOver;

            $evaluations[] = new QuotaDayEvaluation(
                activeRuleName: $rule->name,
                areaCurrentCount: $areaCurrent,
                areaMaxAllowed: $rule->maxPerArea,
                facilityCurrentCount: $facilityCurrent,
                facilityMaxAllowed: $rule->maxPerFacility,
                isAreaOverQuota: $isAreaOver,
                isFacilityOverQuota: $isFacilityOver,
            );

            if ($isOver) {
                $dateFormatted = WorkdayRangeExpander::parseIsoDate($dateIso, 'Datum')->format('d.m.Y');
                $parts = [];
                if ($requesterAreaId !== null) {
                    $areaDisplay = ($requesterAreaName !== null && trim($requesterAreaName) !== '')
                        ? trim($requesterAreaName)
                        : 'Bereich';
                    $parts[] = sprintf('Bereich %s (%d/%d belegt)', $areaDisplay, $areaCurrent, $rule->maxPerArea);
                }
                $parts[] = sprintf('Haus gesamt (%d/%d)', $facilityCurrent, $rule->maxPerFacility);

                $conflictMessages[] = sprintf(
                    '%s-Kontingent ueberschritten am %s: %s',
                    $rule->name,
                    $dateFormatted,
                    implode(', ', $parts),
                );
            }
        }

        $hasConflict = $conflictMessages !== [];
        $warningSummary = null;
        if ($hasConflict) {
            if (count($conflictMessages) <= 2) {
                $warningSummary = implode(' | ', $conflictMessages);
            } else {
                $firstTwo = array_slice($conflictMessages, 0, 2);
                $remaining = count($conflictMessages) - 2;
                $warningSummary = sprintf('%s (+ %d weitere Tage)', implode(' | ', $firstTwo), $remaining);
            }
        }

        return new QuotaEvaluationResult(
            days: $evaluations,
            hasQuotaConflict: $hasConflict,
            warningSummary: $warningSummary,
        );
    }

    /**
     * Builds a privacy-safe capacity calendar for employees across [fromDateIso..toDateIso].
     * Never exposes other employees' names or absence reasons.
     *
     * @param list<OccupiedAbsenceRecord>                $existingAbsences
     * @param list<QuotaRuleDefinition>                  $rules
     * @param array<int, array<int, array<int, string>>> $facilityDayNoticesByYearWeek
     *
     * @return list<CapacityCalendarDay>
     */
    public function buildCapacityCalendar(
        string $fromDateIso,
        string $toDateIso,
        ?AreaId $viewerAreaId,
        array $existingAbsences,
        array $rules,
        array $facilityDayNoticesByYearWeek = [],
    ): array {
        $start = WorkdayRangeExpander::parseIsoDate($fromDateIso, 'Startdatum');
        $end = WorkdayRangeExpander::parseIsoDate($toDateIso, 'Enddatum');

        if ($end < $start) {
            throw new \InvalidArgumentException('Das Enddatum darf nicht vor dem Startdatum liegen.');
        }

        $occupancyByDate = $this->indexOccupancyByDate($existingAbsences, excludeStaffId: null);

        $days = [];
        $current = $start;
        while ($current <= $end) {
            $dayOfWeek = (int) $current->format('N');
            if ($dayOfWeek <= 5) {
                $dateIso = $current->format('Y-m-d');
                $dateLabel = $current->format('d.m.');
                $weekdayShort = self::WEEKDAY_LABELS[$dayOfWeek];
                $isoWeek = IsoWeek::fromDate($current);
                $facilityNotice = $facilityDayNoticesByYearWeek[$isoWeek->year][$isoWeek->week][$dayOfWeek] ?? null;

                if ($this->absenceCatalog->isFacilityFreeDay($facilityNotice)) {
                    $days[] = new CapacityCalendarDay(
                        date: $dateIso,
                        dateLabel: $dateLabel,
                        weekdayShort: $weekdayShort,
                        status: CapacityCalendarDay::STATUS_HOLIDAY,
                        activeRuleName: null,
                        areaFreeSlots: null,
                        areaMaxAllowed: null,
                        facilityFreeSlots: null,
                        facilityMaxAllowed: null,
                        availabilityLabel: 'Feiertag / Frei',
                    );
                    $current = $current->modify('+1 day');
                    continue;
                }

                $rule = $this->resolveActiveRuleForDate($dateIso, $rules);
                $dateOccupancy = $occupancyByDate[$dateIso] ?? [];
                $facilityCurrent = count($dateOccupancy);
                $areaCurrent = 0;

                if ($viewerAreaId !== null) {
                    foreach ($dateOccupancy as $occupiedAreaId) {
                        if ($occupiedAreaId !== null && $occupiedAreaId->equals($viewerAreaId)) {
                            ++$areaCurrent;
                        }
                    }
                }

                if ($rule === null) {
                    $days[] = new CapacityCalendarDay(
                        date: $dateIso,
                        dateLabel: $dateLabel,
                        weekdayShort: $weekdayShort,
                        status: CapacityCalendarDay::STATUS_OPEN,
                        activeRuleName: null,
                        areaFreeSlots: null,
                        areaMaxAllowed: null,
                        facilityFreeSlots: null,
                        facilityMaxAllowed: null,
                        availabilityLabel: 'Frei (kein Kontingent hinterlegt)',
                    );
                    $current = $current->modify('+1 day');
                    continue;
                }

                $facilityFree = max(0, $rule->maxPerFacility - $facilityCurrent);
                $areaFree = $viewerAreaId !== null ? max(0, $rule->maxPerArea - $areaCurrent) : null;

                $effectiveFree = $areaFree !== null ? min($areaFree, $facilityFree) : $facilityFree;
                if ($effectiveFree <= 0) {
                    $status = CapacityCalendarDay::STATUS_FULL;
                } elseif ($effectiveFree === 1) {
                    $status = CapacityCalendarDay::STATUS_TIGHT;
                } else {
                    $status = CapacityCalendarDay::STATUS_OPEN;
                }

                if ($areaFree !== null) {
                    if ($areaFree === 0) {
                        $label = sprintf('0 von %d frei in deinem Bereich (Anfrage mit Hinweis moeglich)', $rule->maxPerArea);
                    } elseif ($facilityFree === 0) {
                        $label = sprintf('Haus-Kontingent ausgeschoepft (0 von %d im Haus)', $rule->maxPerFacility);
                    } else {
                        $label = sprintf('%d von %d frei in deinem Bereich', $areaFree, $rule->maxPerArea);
                    }
                } else {
                    $label = $facilityFree === 0
                        ? sprintf('0 von %d frei im Haus (Anfrage mit Hinweis moeglich)', $rule->maxPerFacility)
                        : sprintf('%d von %d frei im Haus', $facilityFree, $rule->maxPerFacility);
                }

                $days[] = new CapacityCalendarDay(
                    date: $dateIso,
                    dateLabel: $dateLabel,
                    weekdayShort: $weekdayShort,
                    status: $status,
                    activeRuleName: $rule->name,
                    areaFreeSlots: $areaFree,
                    areaMaxAllowed: $viewerAreaId !== null ? $rule->maxPerArea : null,
                    facilityFreeSlots: $facilityFree,
                    facilityMaxAllowed: $rule->maxPerFacility,
                    availabilityLabel: $label,
                );
            }

            $current = $current->modify('+1 day');
        }

        return $days;
    }

    /**
     * Extracts existing quota-relevant absences (Urlaub/AZV/RT/Mehrzeit/Ueberstunden) from workspace snapshots.
     * Excludes inactive staff, staff outside employment/active periods on that date, and staff with outgoing secondments.
     *
     * @param array<int, WorkspaceSnapshot>              $snapshotsByYear
     * @param array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff
     *
     * @return list<OccupiedAbsenceRecord>
     */
    public function extractScheduleAbsences(
        array $snapshotsByYear,
        array $outgoingSecondmentsByStaff = [],
    ): array {
        $records = [];

        foreach ($snapshotsByYear as $year => $snapshot) {
            /** @var array<string, StaffMemberRecord> $staffById */
            $staffById = [];
            foreach ($snapshot->staffMembers as $staff) {
                $staffById[$staff->id->toString()] = $staff;
            }

            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber < 1 || $week->weekNumber > IsoWeek::weeksInYear($year)) {
                    continue;
                }

                $isoWeek = new IsoWeek($year, $week->weekNumber);
                $workdays = $isoWeek->workdays();

                foreach ($week->employeeRows as $row) {
                    $staffKey = $row->staffId->toString();
                    $staff = $staffById[$staffKey] ?? null;
                    if ($staff !== null && !$staff->isActive) {
                        continue;
                    }

                    $areaId = $staff?->areaId;
                    $secondments = $outgoingSecondmentsByStaff[$staffKey] ?? [];

                    foreach ($row->days as $dayOfWeek => $dayEntry) {
                        if ($dayOfWeek < 1 || $dayOfWeek > 5) {
                            continue;
                        }

                        if (!$this->isQuotaRelevantScheduleNote($dayEntry->dayNote)) {
                            continue;
                        }

                        $dayDate = $workdays[$dayOfWeek - 1];
                        if ($staff !== null && !$this->employmentResolver->isEmployedAndActiveOnDate($staff, $dayDate)) {
                            continue;
                        }

                        $dateIso = $dayDate->format('Y-m-d');
                        $isSecondedOut = false;
                        foreach ($secondments as $secondment) {
                            if ($secondment->coversDate($dateIso)) {
                                $isSecondedOut = true;
                                break;
                            }
                        }
                        if ($isSecondedOut) {
                            continue;
                        }

                        $records[] = new OccupiedAbsenceRecord(
                            dateIso: $dateIso,
                            staffId: $row->staffId,
                            areaId: $areaId,
                        );
                    }
                }
            }
        }

        return $records;
    }

    public function isQuotaRelevantScheduleNote(?string $note): bool
    {
        $tokens = $this->absenceCatalog->splitTokens($note);
        if ($tokens === []) {
            return false;
        }

        $rollingAccount = $this->absenceCatalog->rollingAccountType($note);
        if (
            in_array($rollingAccount, [RollingAccountType::Vacation, RollingAccountType::Azv, RollingAccountType::Regeneration], true)
        ) {
            return true;
        }

        foreach ($tokens as $token) {
            $normalized = $this->absenceCatalog->normalize($token);
            if (
                $normalized === 'mehrzeit'
                || str_starts_with($normalized, 'mehrzeit ')
                || $normalized === 'ueberstunden'
                || $normalized === 'ues'
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the winning active quota rule for a date:
     * Specific date-bounded period rules take precedence over default facility rules.
     * When multiple rules overlap at the same precedence tier, the strictest cap is enforced
     * independently for BOTH maxPerArea and maxPerFacility.
     *
     * @param list<QuotaRuleDefinition> $rules
     */
    public function resolveActiveRuleForDate(string $dateIso, array $rules): ?QuotaRuleDefinition
    {
        $matchingSpecific = [];
        $matchingDefaults = [];

        foreach ($rules as $rule) {
            if (!$rule->appliesToDate($dateIso)) {
                continue;
            }

            if ($rule->isDefaultRule()) {
                $matchingDefaults[] = $rule;
            } else {
                $matchingSpecific[] = $rule;
            }
        }

        $tierRules = $matchingSpecific !== [] ? $matchingSpecific : $matchingDefaults;
        if ($tierRules === []) {
            return null;
        }

        if (count($tierRules) === 1) {
            return $tierRules[0];
        }

        usort(
            $tierRules,
            static fn (QuotaRuleDefinition $left, QuotaRuleDefinition $right): int => [$left->maxPerFacility, $left->maxPerArea, $left->id]
                <=> [$right->maxPerFacility, $right->maxPerArea, $right->id],
        );

        $minArea = min(array_map(static fn (QuotaRuleDefinition $r): int => $r->maxPerArea, $tierRules));
        $minFacility = min(array_map(static fn (QuotaRuleDefinition $r): int => $r->maxPerFacility, $tierRules));
        $names = array_values(array_unique(array_map(static fn (QuotaRuleDefinition $r): string => $r->name, $tierRules)));

        $startDateIso = null;
        $endDateIso = null;
        if ($matchingSpecific !== []) {
            $starts = array_values(array_filter(
                array_map(static fn (QuotaRuleDefinition $r): ?string => $r->startDateIso, $tierRules),
                static fn (?string $d): bool => $d !== null,
            ));
            $ends = array_values(array_filter(
                array_map(static fn (QuotaRuleDefinition $r): ?string => $r->endDateIso, $tierRules),
                static fn (?string $d): bool => $d !== null,
            ));
            $startDateIso = $starts !== [] ? max($starts) : null;
            $endDateIso = $ends !== [] ? min($ends) : null;
        }

        return new QuotaRuleDefinition(
            id: $tierRules[0]->id,
            name: implode(' / ', $names),
            startDateIso: $startDateIso,
            endDateIso: $endDateIso,
            maxPerArea: $minArea,
            maxPerFacility: $minFacility,
        );
    }

    /**
     * Builds the management 12-month annual absence and quota-capacity projection for a full calendar year.
     * Enforces Art. 9 DSGVO masking when $canViewSensitive === false and strict area scoping for restricted planners.
     *
     * @param list<AreaId>                               $allowedAreaIds
     * @param array<int, WorkspaceSnapshot>              $snapshotsByYear
     * @param list<AnnualCalendarRequestInput>           $absenceRequests
     * @param list<AnnualCalendarSickInput>              $sickLeaves
     * @param array<string, list<StaffSecondmentRecord>> $outgoingSecondmentsByStaff
     * @param list<QuotaRuleDefinition>                  $rules
     * @param array<string, string>                      $areasById
     * @param array<int, array<int, array<int, string>>> $facilityDayNoticesByYearWeek
     */
    public function buildManagementAnnualCalendar(
        int $year,
        ?AreaId $selectedAreaId,
        array $allowedAreaIds,
        array $snapshotsByYear,
        array $absenceRequests,
        array $sickLeaves,
        array $outgoingSecondmentsByStaff,
        array $rules,
        array $areasById,
        array $facilityDayNoticesByYearWeek = [],
        bool $canViewSensitive = true,
        ?string $todayIso = null,
        ?ScheduleCodeCatalog $effectiveScheduleCodeCatalog = null,
    ): AnnualCalendarProjection {
        $yearStartIso = sprintf('%04d-01-01', $year);
        $yearEndIso = sprintf('%04d-12-31', $year);

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshotsByYear as $snapYear => $snapshot) {
            if ($snapYear === $year) {
                continue;
            }
            foreach ($snapshot->staffMembers as $member) {
                $staffById[$member->id->toString()] = $member;
            }
        }
        if (isset($snapshotsByYear[$year])) {
            foreach ($snapshotsByYear[$year]->staffMembers as $member) {
                $staffById[$member->id->toString()] = $member;
            }
        }

        $isAreaAllowed = static function (?AreaId $areaId) use ($allowedAreaIds): bool {
            if ($allowedAreaIds === []) {
                return true;
            }
            if ($areaId === null) {
                return false;
            }
            foreach ($allowedAreaIds as $allowed) {
                if ($allowed->equals($areaId)) {
                    return true;
                }
            }

            return false;
        };

        $isStaffVisibleInScope = static function (?StaffMemberRecord $staff) use ($selectedAreaId, $isAreaAllowed): bool {
            if ($staff === null) {
                return false;
            }
            if (!$isAreaAllowed($staff->areaId)) {
                return false;
            }
            if ($selectedAreaId !== null) {
                return $staff->areaId !== null && $staff->areaId->equals($selectedAreaId);
            }

            return true;
        };

        $isSecondedOut = static function (string $staffKey, string $dateIso) use ($outgoingSecondmentsByStaff): bool {
            foreach ($outgoingSecondmentsByStaff[$staffKey] ?? [] as $sec) {
                if ($sec->coversDate($dateIso)) {
                    return true;
                }
            }

            return false;
        };

        $isEmployedAndActive = function (StaffMemberRecord $staff, \DateTimeImmutable $date, string $dateIso) use ($isSecondedOut): bool {
            if (!$staff->isActive) {
                return false;
            }
            if (!$this->employmentResolver->isEmployedAndActiveOnDate($staff, $date)) {
                return false;
            }

            return !$isSecondedOut($staff->id->toString(), $dateIso);
        };

        /** @var array<string, array<string, ?AreaId>> $facilityQuotaByDate */
        $facilityQuotaByDate = [];
        /** @var array<string, array<string, ?AreaId>> $facilityPendingQuotaByDate */
        $facilityPendingQuotaByDate = [];
        /** @var array<string, array<string, AnnualCalendarAbsenceEntry>> $visibleApprovedByDate */
        $visibleApprovedByDate = [];
        /** @var array<string, array<string, AnnualCalendarAbsenceEntry>> $visibleSickByDate */
        $visibleSickByDate = [];
        /** @var array<string, array<string, AnnualCalendarAbsenceEntry>> $visiblePendingByDate */
        $visiblePendingByDate = [];

        // 1) Collect existing schedule absences and sick notes across snapshots covering $year
        foreach ($snapshotsByYear as $isoYear => $snapshot) {
            $maxWeeks = IsoWeek::weeksInYear($isoYear);
            $effectiveCatalog = $effectiveScheduleCodeCatalog !== null
                ? AbsenceCodeCatalog::withScheduleCodeCatalog($effectiveScheduleCodeCatalog)
                : AbsenceCodeCatalog::withScheduleCodeCatalog(
                    ScheduleCodeCatalog::merge(facilityCodes: $snapshot->scheduleCodeTemplates),
                );
            $scheduleCatalog = $effectiveScheduleCodeCatalog ?? ScheduleCodeCatalog::merge(facilityCodes: $snapshot->scheduleCodeTemplates);

            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber < 1 || $week->weekNumber > $maxWeeks) {
                    continue;
                }
                $isoWeek = new IsoWeek($isoYear, $week->weekNumber);
                $workdays = $isoWeek->workdays();

                foreach ($week->employeeRows as $row) {
                    $staffKey = $row->staffId->toString();
                    $staff = $staffById[$staffKey] ?? null;
                    if ($staff === null || !$staff->isActive) {
                        continue;
                    }

                    $visible = $isStaffVisibleInScope($staff);
                    $areaIdStr = $staff->areaId?->toString();
                    $areaName = $areaIdStr !== null ? ($areasById[$areaIdStr] ?? null) : null;

                    foreach ($row->days as $dayOfWeek => $dayEntry) {
                        if ($dayOfWeek < 1 || $dayOfWeek > 5 || $dayEntry->dayNote === null || trim($dayEntry->dayNote) === '') {
                            continue;
                        }

                        $dayDate = $workdays[$dayOfWeek - 1];
                        $dateIso = $dayDate->format('Y-m-d');
                        if ($dateIso < $yearStartIso || $dateIso > $yearEndIso) {
                            continue;
                        }
                        if (!$isEmployedAndActive($staff, $dayDate, $dateIso)) {
                            continue;
                        }

                        $note = $dayEntry->dayNote;
                        if ($effectiveCatalog->isSickLeaveNote($note)) {
                            if ($visible) {
                                $visibleSickByDate[$dateIso][$staffKey] = $this->createSickCalendarEntry(
                                    staff: $staff,
                                    areaName: $areaName,
                                    sickType: $this->resolveSickTypeFromNote($note, $effectiveCatalog),
                                    canViewSensitive: $canViewSensitive,
                                );
                            }
                            continue;
                        }

                        $classified = $this->classifyScheduleNote($note, $effectiveCatalog, $scheduleCatalog);
                        if ($classified === null) {
                            continue;
                        }

                        if ($classified['isQuotaRelevant']) {
                            $facilityQuotaByDate[$dateIso][$staffKey] = $staff->areaId;
                        }

                        if ($visible) {
                            $visibleApprovedByDate[$dateIso][$staffKey] = new AnnualCalendarAbsenceEntry(
                                staffId: $staffKey,
                                staffDisplayName: $staff->displayName,
                                areaId: $areaIdStr,
                                areaName: $areaName,
                                category: $classified['category'],
                                typeLabel: $classified['label'],
                                shortCode: $classified['shortCode'],
                                isPending: false,
                                isSick: false,
                                isQuotaRelevant: $classified['isQuotaRelevant'],
                            );
                        }
                    }
                }
            }
        }

        // 2) Overlay AbsenceRequest inputs (Approved, CancellationRequested, Pending)
        foreach ($absenceRequests as $req) {
            $status = $req->status;
            if (!in_array($status, [
                AbsenceRequestStatus::Approved,
                AbsenceRequestStatus::CancellationRequested,
                AbsenceRequestStatus::Pending,
            ], true)) {
                continue;
            }

            $staffKey = $req->staffId->toString();
            $staff = $staffById[$staffKey] ?? null;
            if ($staff === null || !$staff->isActive) {
                continue;
            }

            $clampedStart = max($req->startDateIso, $yearStartIso);
            $clampedEnd = min($req->endDateIso, $yearEndIso);
            if ($clampedEnd < $clampedStart) {
                continue;
            }

            $slots = $this->rangeExpander->expand($clampedStart, $clampedEnd, $facilityDayNoticesByYearWeek);
            $visible = $isStaffVisibleInScope($staff);
            $areaIdStr = $staff->areaId?->toString();
            $areaName = $areaIdStr !== null ? ($areasById[$areaIdStr] ?? null) : null;
            [$category, $shortCode] = $this->classifyRequestType($req->type, $req->customCode);
            $isPending = $status === AbsenceRequestStatus::Pending;

            foreach ($slots as $slot) {
                $slotDate = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum');
                if (!$isEmployedAndActive($staff, $slotDate, $slot->dateIso)) {
                    continue;
                }

                if ($isPending) {
                    $facilityPendingQuotaByDate[$slot->dateIso][$staffKey] = $staff->areaId;
                    if ($visible) {
                        $visiblePendingByDate[$slot->dateIso][$staffKey] = new AnnualCalendarAbsenceEntry(
                            staffId: $staffKey,
                            staffDisplayName: $staff->displayName,
                            areaId: $areaIdStr,
                            areaName: $areaName,
                            category: $category,
                            typeLabel: $req->effectiveLabel,
                            shortCode: $shortCode,
                            isPending: true,
                            isSick: false,
                            isQuotaRelevant: true,
                            recordedByManagement: $req->recordedByManagement,
                            confirmationStatus: $req->employeeConfirmationStatus->value,
                            confirmationLabel: $req->employeeConfirmationStatus->label(),
                            hourlyWindow: $req->hourlyWindow,
                            requestId: $req->requestId,
                        );
                    }
                } else {
                    $facilityQuotaByDate[$slot->dateIso][$staffKey] = $staff->areaId;
                    if ($visible) {
                        $visibleApprovedByDate[$slot->dateIso][$staffKey] = new AnnualCalendarAbsenceEntry(
                            staffId: $staffKey,
                            staffDisplayName: $staff->displayName,
                            areaId: $areaIdStr,
                            areaName: $areaName,
                            category: $category,
                            typeLabel: $req->effectiveLabel,
                            shortCode: $shortCode,
                            isPending: false,
                            isSick: false,
                            isQuotaRelevant: true,
                            recordedByManagement: $req->recordedByManagement,
                            confirmationStatus: $req->employeeConfirmationStatus->value,
                            confirmationLabel: $req->employeeConfirmationStatus->label(),
                            hourlyWindow: $req->hourlyWindow,
                            requestId: $req->requestId,
                        );
                    }
                }
            }
        }

        // 3) Overlay SickLeave inputs (highest precedence for sick status; strictly masked when !$canViewSensitive)
        foreach ($sickLeaves as $sick) {
            $staffKey = $sick->staffId->toString();
            $staff = $staffById[$staffKey] ?? null;
            if ($staff === null || !$staff->isActive) {
                continue;
            }
            if (!$isStaffVisibleInScope($staff)) {
                continue;
            }

            $clampedStart = max($sick->startDateIso, $yearStartIso);
            $clampedEnd = min($sick->endDateIso, $yearEndIso);
            if ($clampedEnd < $clampedStart) {
                continue;
            }

            $slots = $this->rangeExpander->expand($clampedStart, $clampedEnd, $facilityDayNoticesByYearWeek);
            $areaIdStr = $staff->areaId?->toString();
            $areaName = $areaIdStr !== null ? ($areasById[$areaIdStr] ?? null) : null;

            foreach ($slots as $slot) {
                $slotDate = WorkdayRangeExpander::parseIsoDate($slot->dateIso, 'Datum');
                if (!$isEmployedAndActive($staff, $slotDate, $slot->dateIso)) {
                    continue;
                }

                $visibleSickByDate[$slot->dateIso][$staffKey] = $this->createSickCalendarEntry(
                    staff: $staff,
                    areaName: $areaName,
                    sickType: $sick->sickLeaveType,
                    canViewSensitive: $canViewSensitive,
                );
            }
        }

        // 4) Build 12 months (Jan..Dec)
        $utc = new \DateTimeZone('UTC');
        $months = [];
        /** @var array<string, AnnualCalendarDay> $daysByDateIso */
        $daysByDateIso = [];
        $totalApprovedAbsenceDays = 0;
        $totalPendingRequestDays = 0;
        $reachedDaysCount = 0;
        $tightDaysCount = 0;

        for ($month = 1; $month <= 12; ++$month) {
            $firstDay = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $utc);
            $daysInMonth = (int) $firstDay->format('t');
            $leadingEmptyDays = ((int) $firstDay->format('N')) - 1;
            $monthDays = [];

            for ($d = 1; $d <= $daysInMonth; ++$d) {
                $date = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $d), $utc);
                $dateIso = $date->format('Y-m-d');
                $dateGerman = $date->format('d.m.Y');
                $dayOfWeek = (int) $date->format('N');
                $weekdayShort = self::WEEKDAY_LABELS[$dayOfWeek];
                $isToday = $todayIso !== null && $dateIso === $todayIso;

                if ($dayOfWeek >= 6) {
                    $dayDto = new AnnualCalendarDay(
                        dateIso: $dateIso,
                        dateGerman: $dateGerman,
                        weekdayShort: $weekdayShort,
                        dayOfMonth: $d,
                        isWeekend: true,
                        isHoliday: false,
                        holidayLabel: null,
                        status: AnnualCalendarDay::STATUS_NONE,
                        approvedCount: 0,
                        quotaCount: 0,
                        sickCount: 0,
                        pendingCount: 0,
                        approvedByCategory: [],
                        ruleStatus: null,
                        entries: [],
                        compactBadgeText: '',
                        ariaLabel: sprintf('%s, %s: Wochenende', $weekdayShort, $dateGerman),
                        isToday: $isToday,
                    );
                    $monthDays[] = $dayDto;
                    $daysByDateIso[$dateIso] = $dayDto;
                    continue;
                }

                $isoWeek = IsoWeek::fromDate($date);
                $facilityNotice = $facilityDayNoticesByYearWeek[$isoWeek->year][$isoWeek->week][$dayOfWeek] ?? null;
                if ($this->absenceCatalog->isFacilityFreeDay($facilityNotice)) {
                    $holidayLabel = trim((string) $facilityNotice);
                    $dayDto = new AnnualCalendarDay(
                        dateIso: $dateIso,
                        dateGerman: $dateGerman,
                        weekdayShort: $weekdayShort,
                        dayOfMonth: $d,
                        isWeekend: false,
                        isHoliday: true,
                        holidayLabel: $holidayLabel !== '' ? $holidayLabel : 'Feiertag / Frei',
                        status: AnnualCalendarDay::STATUS_HOLIDAY,
                        approvedCount: 0,
                        quotaCount: 0,
                        sickCount: 0,
                        pendingCount: 0,
                        approvedByCategory: [],
                        ruleStatus: null,
                        entries: [],
                        compactBadgeText: 'Frei',
                        ariaLabel: sprintf('%s, %s: Feiertag / Einrichtungsfrei (%s)', $weekdayShort, $dateGerman, $holidayLabel !== '' ? $holidayLabel : 'Frei'),
                        isToday: $isToday,
                    );
                    $monthDays[] = $dayDto;
                    $daysByDateIso[$dateIso] = $dayDto;
                    continue;
                }

                $dayApprovedMap = $visibleApprovedByDate[$dateIso] ?? [];
                $daySickMap = $visibleSickByDate[$dateIso] ?? [];
                $dayPendingMap = $visiblePendingByDate[$dateIso] ?? [];

                // Deduplicate: if a staff member is marked sick on this day, sick takes precedence over stale approved entry
                foreach (array_keys($daySickMap) as $sickStaffKey) {
                    unset($dayApprovedMap[$sickStaffKey]);
                }

                /** @var list<AnnualCalendarAbsenceEntry> $entries */
                $entries = [];
                /** @var array<string, int> $approvedByCategory */
                $approvedByCategory = [];
                $approvedCount = 0;
                $quotaCount = 0;
                $sickCount = 0;

                foreach ($dayApprovedMap as $entry) {
                    $entries[] = $entry;
                    ++$approvedCount;
                    if ($entry->isQuotaRelevant) {
                        ++$quotaCount;
                    }
                    $approvedByCategory[$entry->category] = ($approvedByCategory[$entry->category] ?? 0) + 1;
                }

                foreach ($daySickMap as $entry) {
                    $entries[] = $entry;
                    if ($canViewSensitive) {
                        ++$sickCount;
                    } else {
                        // Art. 9 DSGVO: fold into neutral absent count without revealing health status
                        ++$approvedCount;
                        $approvedByCategory[AnnualCalendarAbsenceEntry::CATEGORY_ABSENT_NEUTRAL] = ($approvedByCategory[AnnualCalendarAbsenceEntry::CATEGORY_ABSENT_NEUTRAL] ?? 0) + 1;
                    }
                }

                $pendingCount = 0;
                foreach ($dayPendingMap as $entry) {
                    $entries[] = $entry;
                    ++$pendingCount;
                }

                usort(
                    $entries,
                    static fn (AnnualCalendarAbsenceEntry $a, AnnualCalendarAbsenceEntry $b): int => [
                        $a->isPending ? 2 : ($a->isSick ? 1 : 0),
                        mb_strtolower($a->staffDisplayName, 'UTF-8'),
                    ] <=> [
                        $b->isPending ? 2 : ($b->isSick ? 1 : 0),
                        mb_strtolower($b->staffDisplayName, 'UTF-8'),
                    ],
                );

                // Quota rule evaluation for this date
                $activeRule = $this->resolveActiveRuleForDate($dateIso, $rules);
                $ruleStatus = null;

                if ($activeRule !== null) {
                    $facilityDateOcc = $facilityQuotaByDate[$dateIso] ?? [];
                    $facilityDatePending = $facilityPendingQuotaByDate[$dateIso] ?? [];
                    $facilityCurrent = count($facilityDateOcc);
                    $facilityPending = count($facilityDatePending);

                    // Area counts (respecting $selectedAreaId and $allowedAreaIds)
                    $areaCurrent = 0;
                    $areaPending = 0;
                    $resolvedAreaName = null;

                    if ($selectedAreaId !== null) {
                        $selectedKey = $selectedAreaId->toString();
                        $resolvedAreaName = $areasById[$selectedKey] ?? 'Bereich';
                        foreach ($facilityDateOcc as $occAreaId) {
                            if ($occAreaId !== null && $occAreaId->equals($selectedAreaId)) {
                                ++$areaCurrent;
                            }
                        }
                        foreach ($facilityDatePending as $pendAreaId) {
                            if ($pendAreaId !== null && $pendAreaId->equals($selectedAreaId)) {
                                ++$areaPending;
                            }
                        }
                    } else {
                        /** @var array<string, int> $occByArea */
                        $occByArea = [];
                        /** @var array<string, int> $pendByArea */
                        $pendByArea = [];
                        foreach ($areasById as $aId => $aName) {
                            if ($isAreaAllowed(AreaId::fromString($aId))) {
                                $occByArea[$aId] = 0;
                                $pendByArea[$aId] = 0;
                            }
                        }
                        foreach ($facilityDateOcc as $occAreaId) {
                            if ($occAreaId !== null && $isAreaAllowed($occAreaId)) {
                                $k = $occAreaId->toString();
                                $occByArea[$k] = ($occByArea[$k] ?? 0) + 1;
                            }
                        }
                        foreach ($facilityDatePending as $pendAreaId) {
                            if ($pendAreaId !== null && $isAreaAllowed($pendAreaId)) {
                                $k = $pendAreaId->toString();
                                $pendByArea[$k] = ($pendByArea[$k] ?? 0) + 1;
                            }
                        }

                        $worstAreaId = null;
                        foreach ($occByArea as $aId => $cnt) {
                            $pCnt = $pendByArea[$aId] ?? 0;
                            if ($worstAreaId === null) {
                                $worstAreaId = $aId;
                                $areaCurrent = $cnt;
                                $areaPending = $pCnt;
                                continue;
                            }
                            if (
                                $cnt > $areaCurrent
                                || ($cnt === $areaCurrent && ($cnt + $pCnt) > ($areaCurrent + $areaPending))
                                || ($cnt === $areaCurrent && ($cnt + $pCnt) === ($areaCurrent + $areaPending) && strcmp($areasById[$aId] ?? $aId, $areasById[$worstAreaId] ?? $worstAreaId) < 0)
                            ) {
                                $worstAreaId = $aId;
                                $areaCurrent = $cnt;
                                $areaPending = $pCnt;
                            }
                        }
                        if ($worstAreaId !== null) {
                            $resolvedAreaName = $areasById[$worstAreaId] ?? 'Bereich';
                        }
                    }

                    $isAreaReached = $resolvedAreaName !== null && $this->isQuotaReached($areaCurrent, $activeRule->maxPerArea);
                    $isAreaTight = $resolvedAreaName !== null && !$isAreaReached && $this->isQuotaTight($areaCurrent, $areaPending, $activeRule->maxPerArea);
                    $isFacilityReached = $this->isQuotaReached($facilityCurrent, $activeRule->maxPerFacility);
                    $isFacilityTight = !$isFacilityReached && $this->isQuotaTight($facilityCurrent, $facilityPending, $activeRule->maxPerFacility);

                    $ruleStatus = new AnnualCalendarRuleStatus(
                        ruleName: $activeRule->name,
                        startDateIso: $activeRule->startDateIso,
                        endDateIso: $activeRule->endDateIso,
                        areaCurrentCount: $areaCurrent,
                        areaMaxAllowed: $activeRule->maxPerArea,
                        areaName: $resolvedAreaName,
                        isAreaReached: $isAreaReached,
                        isAreaTight: $isAreaTight,
                        facilityCurrentCount: $facilityCurrent,
                        facilityMaxAllowed: $activeRule->maxPerFacility,
                        isFacilityReached: $isFacilityReached,
                        isFacilityTight: $isFacilityTight,
                    );

                    if ($isAreaReached || $isFacilityReached) {
                        $status = AnnualCalendarDay::STATUS_REACHED;
                    } elseif ($isAreaTight || $isFacilityTight) {
                        $status = AnnualCalendarDay::STATUS_TIGHT;
                    } elseif ($approvedCount > 0 || $sickCount > 0 || $pendingCount > 0) {
                        $status = AnnualCalendarDay::STATUS_OPEN;
                    } else {
                        $status = AnnualCalendarDay::STATUS_NONE;
                    }
                } else {
                    $status = ($approvedCount > 0 || $sickCount > 0 || $pendingCount > 0)
                        ? AnnualCalendarDay::STATUS_OPEN
                        : AnnualCalendarDay::STATUS_NONE;
                }

                $totalApprovedAbsenceDays += $approvedCount;
                $totalPendingRequestDays += $pendingCount;
                if ($status === AnnualCalendarDay::STATUS_REACHED) {
                    ++$reachedDaysCount;
                } elseif ($status === AnnualCalendarDay::STATUS_TIGHT) {
                    ++$tightDaysCount;
                }

                $compactBadge = $this->buildCompactBadgeText(
                    selectedAreaId: $selectedAreaId,
                    ruleStatus: $ruleStatus,
                    status: $status,
                    approvedCount: $approvedCount,
                    quotaCount: $quotaCount,
                    sickCount: $sickCount,
                    pendingCount: $pendingCount,
                    canViewSensitive: $canViewSensitive,
                );

                $ariaLabel = $this->buildAnnualDayAriaLabel(
                    weekdayShort: $weekdayShort,
                    dateGerman: $dateGerman,
                    status: $status,
                    ruleStatus: $ruleStatus,
                    approvedCount: $approvedCount,
                    sickCount: $sickCount,
                    pendingCount: $pendingCount,
                    canViewSensitive: $canViewSensitive,
                );

                $dayDto = new AnnualCalendarDay(
                    dateIso: $dateIso,
                    dateGerman: $dateGerman,
                    weekdayShort: $weekdayShort,
                    dayOfMonth: $d,
                    isWeekend: false,
                    isHoliday: false,
                    holidayLabel: null,
                    status: $status,
                    approvedCount: $approvedCount,
                    quotaCount: $quotaCount,
                    sickCount: $sickCount,
                    pendingCount: $pendingCount,
                    approvedByCategory: $approvedByCategory,
                    ruleStatus: $ruleStatus,
                    entries: $entries,
                    compactBadgeText: $compactBadge,
                    ariaLabel: $ariaLabel,
                    isToday: $isToday,
                );
                $monthDays[] = $dayDto;
                $daysByDateIso[$dateIso] = $dayDto;
            }

            $months[] = new AnnualCalendarMonth(
                monthNumber: $month,
                monthName: self::MONTH_NAMES[$month],
                leadingEmptyDays: $leadingEmptyDays,
                days: $monthDays,
            );
        }

        return new AnnualCalendarProjection(
            year: $year,
            selectedAreaId: $selectedAreaId?->toString(),
            selectedAreaName: $selectedAreaId !== null ? ($areasById[$selectedAreaId->toString()] ?? null) : null,
            canViewSensitive: $canViewSensitive,
            months: $months,
            daysByDateIso: $daysByDateIso,
            totalApprovedAbsenceDays: $totalApprovedAbsenceDays,
            totalPendingRequestDays: $totalPendingRequestDays,
            reachedDaysCount: $reachedDaysCount,
            tightDaysCount: $tightDaysCount,
        );
    }

    private function isQuotaReached(int $current, int $max): bool
    {
        if ($max <= 0) {
            return true;
        }

        return $current >= $max;
    }

    private function isQuotaTight(int $current, int $pending, int $max): bool
    {
        if ($max <= 0 || $current >= $max) {
            return false;
        }

        if ($current > 0 && ($current >= $max - 1 || ($current / $max) >= 0.75)) {
            return true;
        }

        return $pending > 0 && ($current + $pending) >= $max;
    }

    private function createSickCalendarEntry(
        StaffMemberRecord $staff,
        ?string $areaName,
        SickLeaveType $sickType,
        bool $canViewSensitive,
    ): AnnualCalendarAbsenceEntry {
        if (!$canViewSensitive) {
            return new AnnualCalendarAbsenceEntry(
                staffId: $staff->id->toString(),
                staffDisplayName: $staff->displayName,
                areaId: $staff->areaId?->toString(),
                areaName: $areaName,
                category: AnnualCalendarAbsenceEntry::CATEGORY_ABSENT_NEUTRAL,
                typeLabel: 'Abwesend',
                shortCode: 'A',
                isPending: false,
                isSick: false,
                isQuotaRelevant: false,
            );
        }

        $shortCode = match ($sickType) {
            SickLeaveType::Karenztag => 'KO',
            SickLeaveType::KrankMitAttest => 'KA',
            SickLeaveType::Kindkrank => 'KK',
            SickLeaveType::Krank => 'K',
        };

        return new AnnualCalendarAbsenceEntry(
            staffId: $staff->id->toString(),
            staffDisplayName: $staff->displayName,
            areaId: $staff->areaId?->toString(),
            areaName: $areaName,
            category: AnnualCalendarAbsenceEntry::CATEGORY_SICK,
            typeLabel: $sickType->label(),
            shortCode: $shortCode,
            isPending: false,
            isSick: true,
            isQuotaRelevant: false,
        );
    }

    private function resolveSickTypeFromNote(string $note, AbsenceCodeCatalog $catalog): SickLeaveType
    {
        return match ($catalog->annualCounterType($note)) {
            AnnualCounterType::Karenztag => SickLeaveType::Karenztag,
            AnnualCounterType::KrankMitAttest => SickLeaveType::KrankMitAttest,
            AnnualCounterType::Kindkrank => SickLeaveType::Kindkrank,
            default => SickLeaveType::Krank,
        };
    }

    /**
     * @return ?array{category: string, label: string, shortCode: string, isQuotaRelevant: bool}
     */
    private function classifyScheduleNote(
        string $note,
        AbsenceCodeCatalog $catalog,
        ScheduleCodeCatalog $scheduleCatalog,
    ): ?array {
        $rolling = $catalog->rollingAccountType($note);
        if ($rolling === RollingAccountType::Vacation) {
            return ['category' => AnnualCalendarAbsenceEntry::CATEGORY_URLAUB, 'label' => 'Urlaub', 'shortCode' => 'U', 'isQuotaRelevant' => true];
        }
        if ($rolling === RollingAccountType::Azv) {
            return ['category' => AnnualCalendarAbsenceEntry::CATEGORY_AZV, 'label' => 'AZV', 'shortCode' => 'AZV', 'isQuotaRelevant' => true];
        }
        if ($rolling === RollingAccountType::Regeneration) {
            return ['category' => AnnualCalendarAbsenceEntry::CATEGORY_RT, 'label' => 'Regenerationstag (RT)', 'shortCode' => 'RT', 'isQuotaRelevant' => true];
        }
        if ($this->isQuotaRelevantScheduleNote($note)) {
            return ['category' => AnnualCalendarAbsenceEntry::CATEGORY_OVERTIME_REDUCTION, 'label' => 'Mehrzeitabbau', 'shortCode' => 'MZ', 'isQuotaRelevant' => true];
        }
        if ($catalog->annualCounterType($note) === AnnualCounterType::Bildungsurlaub) {
            return ['category' => AnnualCalendarAbsenceEntry::CATEGORY_BU, 'label' => 'Bildungsurlaub (BU)', 'shortCode' => 'BU', 'isQuotaRelevant' => false];
        }

        foreach ($catalog->splitTokens($note) as $token) {
            $customDef = $scheduleCatalog->matchCustomToken($token);
            if ($customDef !== null && !in_array($customDef->effect, [ScheduleCodeEffect::HintOnly, ScheduleCodeEffect::NoBreakOverride], true)) {
                return [
                    'category' => AnnualCalendarAbsenceEntry::CATEGORY_CUSTOM,
                    'label' => $customDef->fullName,
                    'shortCode' => $customDef->code,
                    'isQuotaRelevant' => false,
                ];
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function classifyRequestType(AbsenceRequestType $type, ?string $customCode): array
    {
        return match ($type) {
            AbsenceRequestType::Urlaub => [AnnualCalendarAbsenceEntry::CATEGORY_URLAUB, 'U'],
            AbsenceRequestType::Azv => [AnnualCalendarAbsenceEntry::CATEGORY_AZV, 'AZV'],
            AbsenceRequestType::Regenerationstag => [AnnualCalendarAbsenceEntry::CATEGORY_RT, 'RT'],
            AbsenceRequestType::Bildungsurlaub => [AnnualCalendarAbsenceEntry::CATEGORY_BU, 'BU'],
            AbsenceRequestType::OvertimeReductionDay,
            AbsenceRequestType::OvertimeReductionHourly => [AnnualCalendarAbsenceEntry::CATEGORY_OVERTIME_REDUCTION, 'MZ'],
            AbsenceRequestType::CustomCode => [AnnualCalendarAbsenceEntry::CATEGORY_CUSTOM, $customCode ?? 'CODE'],
        };
    }

    private function buildCompactBadgeText(
        ?AreaId $selectedAreaId,
        ?AnnualCalendarRuleStatus $ruleStatus,
        string $status,
        int $approvedCount,
        int $quotaCount,
        int $sickCount,
        int $pendingCount,
        bool $canViewSensitive,
    ): string {
        if ($ruleStatus !== null && ($status === AnnualCalendarDay::STATUS_REACHED || $status === AnnualCalendarDay::STATUS_TIGHT || $quotaCount > 0)) {
            if ($selectedAreaId !== null && $ruleStatus->areaName !== null) {
                return sprintf('%d/%d', $ruleStatus->areaCurrentCount, $ruleStatus->areaMaxAllowed);
            }
            if (($ruleStatus->isAreaReached || $ruleStatus->isAreaTight) && $ruleStatus->areaName !== null) {
                return sprintf('%d/%d', $ruleStatus->areaCurrentCount, $ruleStatus->areaMaxAllowed);
            }
            if ($ruleStatus->isFacilityReached || $ruleStatus->isFacilityTight || $quotaCount > 0) {
                return sprintf('%d/%d', $ruleStatus->facilityCurrentCount, $ruleStatus->facilityMaxAllowed);
            }
        }

        if ($approvedCount > 0) {
            return sprintf('%dA', $approvedCount);
        }

        if ($canViewSensitive && $sickCount > 0) {
            return sprintf('%dK', $sickCount);
        }

        if ($pendingCount > 0) {
            return sprintf('+%d?', $pendingCount);
        }

        return '';
    }

    private function buildAnnualDayAriaLabel(
        string $weekdayShort,
        string $dateGerman,
        string $status,
        ?AnnualCalendarRuleStatus $ruleStatus,
        int $approvedCount,
        int $sickCount,
        int $pendingCount,
        bool $canViewSensitive,
    ): string {
        $parts = [sprintf('%s, %s', $weekdayShort, $dateGerman)];

        if ($ruleStatus !== null) {
            if ($ruleStatus->areaName !== null) {
                $areaSuffix = $ruleStatus->isAreaReached ? ' - Limit erreicht' : ($ruleStatus->isAreaTight ? ' - knapp' : '');
                $parts[] = sprintf('Bereich %s: %d von %d%s', $ruleStatus->areaName, $ruleStatus->areaCurrentCount, $ruleStatus->areaMaxAllowed, $areaSuffix);
            }
            $facSuffix = $ruleStatus->isFacilityReached ? ' - Limit erreicht' : ($ruleStatus->isFacilityTight ? ' - knapp' : '');
            $parts[] = sprintf('Haus: %d von %d%s', $ruleStatus->facilityCurrentCount, $ruleStatus->facilityMaxAllowed, $facSuffix);
        } elseif ($status === AnnualCalendarDay::STATUS_NONE) {
            $parts[] = 'Keine Abwesenheiten';
        }

        if ($approvedCount > 0) {
            $parts[] = sprintf('%d genehmigte Abwesenheit(en)', $approvedCount);
        }
        if ($canViewSensitive && $sickCount > 0) {
            $parts[] = sprintf('%d Krankmeldung(en)', $sickCount);
        }
        if ($pendingCount > 0) {
            $parts[] = sprintf('%d offene Anfrage(n)', $pendingCount);
        }

        return implode(', ', $parts);
    }

    /**
     * Deduplicates existing absences by (dateIso, staffId) so a staff member present in both
     * approved requests and the schedule is never double-counted.
     *
     * @param list<OccupiedAbsenceRecord> $existingAbsences
     *
     * @return array<string, array<string, ?AreaId>> keyed by dateIso -> staffIdString -> ?AreaId
     */
    private function indexOccupancyByDate(array $existingAbsences, ?StaffId $excludeStaffId): array
    {
        $indexed = [];
        foreach ($existingAbsences as $record) {
            if ($excludeStaffId !== null && $record->staffId->equals($excludeStaffId)) {
                continue;
            }

            $indexed[$record->dateIso][$record->staffId->toString()] = $record->areaId;
        }

        return $indexed;
    }
}
