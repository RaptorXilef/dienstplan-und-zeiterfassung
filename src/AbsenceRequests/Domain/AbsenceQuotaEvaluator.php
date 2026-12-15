<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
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
    ];

    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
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
                    date: $dateIso,
                    activeRuleName: null,
                    areaCurrentCount: $areaCurrent,
                    areaMaxAllowed: null,
                    facilityCurrentCount: $facilityCurrent,
                    facilityMaxAllowed: null,
                    isAreaOverQuota: false,
                    isFacilityOverQuota: false,
                    isOverQuota: false,
                );

                continue;
            }

            $isAreaOver = $requesterAreaId !== null && ($areaCurrent + 1) > $rule->maxPerArea;
            $isFacilityOver = ($facilityCurrent + 1) > $rule->maxPerFacility;
            $isOver = $isAreaOver || $isFacilityOver;

            $evaluations[] = new QuotaDayEvaluation(
                date: $dateIso,
                activeRuleName: $rule->name,
                areaCurrentCount: $areaCurrent,
                areaMaxAllowed: $rule->maxPerArea,
                facilityCurrentCount: $facilityCurrent,
                facilityMaxAllowed: $rule->maxPerFacility,
                isAreaOverQuota: $isAreaOver,
                isFacilityOverQuota: $isFacilityOver,
                isOverQuota: $isOver,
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
     *
     * @param array<int, WorkspaceSnapshot> $snapshotsByYear
     *
     * @return list<OccupiedAbsenceRecord>
     */
    public function extractScheduleAbsences(array $snapshotsByYear): array
    {
        $records = [];

        foreach ($snapshotsByYear as $year => $snapshot) {
            /** @var array<string, ?AreaId> $areaByStaff */
            $areaByStaff = [];
            foreach ($snapshot->staffMembers as $staff) {
                $areaByStaff[$staff->id->toString()] = $staff->areaId;
            }

            foreach ($snapshot->weeks as $week) {
                if ($week->weekNumber < 1 || $week->weekNumber > IsoWeek::weeksInYear($year)) {
                    continue;
                }

                $isoWeek = new IsoWeek($year, $week->weekNumber);
                $workdays = $isoWeek->workdays();

                foreach ($week->employeeRows as $row) {
                    $staffKey = $row->staffId->toString();
                    $areaId = $areaByStaff[$staffKey] ?? null;

                    foreach ($row->days as $dayOfWeek => $dayEntry) {
                        if ($dayOfWeek < 1 || $dayOfWeek > 5) {
                            continue;
                        }

                        if (!$this->isQuotaRelevantScheduleNote($dayEntry->dayNote)) {
                            continue;
                        }

                        $records[] = new OccupiedAbsenceRecord(
                            dateIso: $workdays[$dayOfWeek - 1]->format('Y-m-d'),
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
            $rollingAccount === RollingAccountType::Vacation
            || $rollingAccount === RollingAccountType::Azv
            || $rollingAccount === RollingAccountType::Regeneration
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

        if ($matchingSpecific !== []) {
            usort(
                $matchingSpecific,
                static fn (QuotaRuleDefinition $left, QuotaRuleDefinition $right): int => [$left->maxPerArea, $left->maxPerFacility, $left->id]
                    <=> [$right->maxPerArea, $right->maxPerFacility, $right->id],
            );

            return $matchingSpecific[0];
        }

        if ($matchingDefaults !== []) {
            usort(
                $matchingDefaults,
                static fn (QuotaRuleDefinition $left, QuotaRuleDefinition $right): int => [$left->maxPerArea, $left->maxPerFacility, $left->id]
                    <=> [$right->maxPerArea, $right->maxPerFacility, $right->id],
            );

            return $matchingDefaults[0];
        }

        return null;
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
