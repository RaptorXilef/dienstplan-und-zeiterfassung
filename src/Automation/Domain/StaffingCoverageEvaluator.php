<?php

declare(strict_types=1);

namespace App\Automation\Domain;

use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Automation\CoverageWindowIssue;
use App\Contracts\Automation\DayRuleCoverageFinding;
use App\Contracts\Automation\StaffingCoverageEvaluatorInterface;
use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\IsoWeek;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class StaffingCoverageEvaluator implements StaffingCoverageEvaluatorInterface
{
    private CoverageIntervalSplitter $intervalSplitter;

    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
        ?CoverageIntervalSplitter $intervalSplitter = null,
    ) {
        $this->intervalSplitter = $intervalSplitter ?? new CoverageIntervalSplitter($absenceCatalog, $employmentResolver);
    }

    /**
     * @param list<StaffMemberRecord>  $staffMembers
     * @param list<StaffingRuleRecord> $rules
     * @param array<string, string>    $areaNamesById
     */
    public function evaluate(
        WeekScheduleRecord $weekSchedule,
        array $staffMembers,
        array $rules,
        array $areaNamesById = [],
        ?int $planningYear = null,
    ): WeekCoverageReport {
        /** @var array<string, StaffMemberRecord> $activeStaffById */
        $activeStaffById = [];
        foreach ($staffMembers as $staff) {
            if ($staff->isActive && $staff->isScheduledInRoster) {
                $activeStaffById[$staff->id->toString()] = $staff;
            }
        }

        /** @var array<string, EmployeeWeekRecord> $rowsByStaffId */
        $rowsByStaffId = [];
        foreach ($weekSchedule->employeeRows as $row) {
            $rowsByStaffId[$row->staffId->toString()] = $row;
        }

        $isoWeek = $planningYear !== null ? new IsoWeek($planningYear, $weekSchedule->weekNumber) : null;

        $findings = [];
        $violationCount = 0;
        $belowIdealCount = 0;
        $optimalCount = 0;
        $holidaySkippedCount = 0;

        foreach ($rules as $rule) {
            if (!$rule->isActive) {
                continue;
            }

            foreach ($this->resolveRuleTargets($rule, $areaNamesById) as $target) {
                foreach ($rule->weekdays as $dayOfWeek) {
                    $dayDate = $isoWeek?->weekday($dayOfWeek);

                    $finding = $this->evaluateRuleForDay(
                        rule: $rule,
                        effectiveAreaId: $target['areaId'],
                        areaIdString: $target['areaIdString'],
                        areaName: $target['areaName'],
                        dayOfWeek: $dayOfWeek,
                        dayDate: $dayDate,
                        facilityDayNotice: $weekSchedule->facilityDayNotices[$dayOfWeek] ?? null,
                        activeStaffById: $activeStaffById,
                        rowsByStaffId: $rowsByStaffId,
                    );

                    $findings[] = $finding;

                    match ($finding->status) {
                        CoverageStatus::Violation => ++$violationCount,
                        CoverageStatus::BelowIdeal => ++$belowIdealCount,
                        CoverageStatus::Optimal => ++$optimalCount,
                        CoverageStatus::HolidaySkipped => ++$holidaySkippedCount,
                    };
                }
            }
        }

        return new WeekCoverageReport(
            weekNumber: $weekSchedule->weekNumber,
            violationCount: $violationCount,
            belowIdealCount: $belowIdealCount,
            optimalCount: $optimalCount,
            holidaySkippedCount: $holidaySkippedCount,
            findings: $findings,
        );
    }

    /**
     * @param array<string, string> $areaNamesById
     *
     * @return list<array{areaId: ?AreaId, areaIdString: ?string, areaName: ?string}>
     */
    private function resolveRuleTargets(StaffingRuleRecord $rule, array $areaNamesById): array
    {
        if ($rule->scopeMode === StaffingRuleScopeMode::EachArea) {
            $sortedAreas = $areaNamesById;
            uksort(
                $sortedAreas,
                static fn (string $a, string $b): int => [mb_strtolower($areaNamesById[$a]), $a] <=> [mb_strtolower($areaNamesById[$b]), $b],
            );

            $targets = [];
            foreach ($sortedAreas as $id => $name) {
                $targets[] = [
                    'areaId' => AreaId::fromString($id),
                    'areaIdString' => $id,
                    'areaName' => $name,
                ];
            }

            return $targets;
        }

        $areaIdString = $rule->areaId?->toString();

        return [[
            'areaId' => $rule->areaId,
            'areaIdString' => $areaIdString,
            'areaName' => $areaIdString !== null ? ($areaNamesById[$areaIdString] ?? null) : null,
        ]];
    }

    /**
     * @param array<string, StaffMemberRecord>  $activeStaffById
     * @param array<string, EmployeeWeekRecord> $rowsByStaffId
     */
    private function evaluateRuleForDay(
        StaffingRuleRecord $rule,
        ?AreaId $effectiveAreaId,
        ?string $areaIdString,
        ?string $areaName,
        int $dayOfWeek,
        ?\DateTimeImmutable $dayDate,
        ?string $facilityDayNotice,
        array $activeStaffById,
        array $rowsByStaffId,
    ): DayRuleCoverageFinding {
        if ($this->absenceCatalog->isFacilityFreeDay($facilityDayNotice)) {
            return new DayRuleCoverageFinding(
                ruleId: $rule->id,
                ruleName: $rule->name,
                areaId: $areaIdString,
                areaName: $areaName,
                dayOfWeek: $dayOfWeek,
                windowStartFormatted: $rule->startFormatted(),
                windowEndFormatted: $rule->endFormatted(),
                minStaff: $rule->minStaff,
                idealStaff: $rule->idealStaff,
                maxStaff: $rule->maxStaff,
                minQualifiedAdults: $rule->minQualifiedAdults,
                requireKeyHolder: $rule->requireKeyHolder,
                minObservedStaff: 0,
                maxObservedStaff: 0,
                minObservedQualifiedAdults: 0,
                keyHolderCovered: true,
                status: CoverageStatus::HolidaySkipped,
                issues: [],
            );
        }

        $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
        $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;

        /** @var array<int, int> $boundaryMap */
        $boundaryMap = [
            $ruleStart => $ruleStart,
            $ruleEnd => $ruleEnd,
        ];

        /** @var list<array{isQualifiedAdult: bool, isKeyHolder: bool, intervals: list<array{start: int, end: int}>}> $eligiblePresence */
        $eligiblePresence = [];

        foreach ($activeStaffById as $staffIdString => $staff) {
            $dayEntry = $rowsByStaffId[$staffIdString]->days[$dayOfWeek] ?? null;
            if ($dayEntry === null) {
                continue;
            }

            $dayCoverage = $this->intervalSplitter->splitDay($staff, $dayEntry, $dayDate);
            $scopedIntervals = $dayCoverage->intervalsForScope($effectiveAreaId);
            if ($scopedIntervals === []) {
                continue;
            }

            $intervals = $this->intervalSplitter->clipIntervals($scopedIntervals, $ruleStart, $ruleEnd);
            if ($intervals === []) {
                continue;
            }

            foreach ($intervals as $interval) {
                $boundaryMap[$interval['start']] = $interval['start'];
                $boundaryMap[$interval['end']] = $interval['end'];
            }

            $isQualifiedAdult = $dayDate !== null
                ? $this->employmentResolver->isQualifiedAdultOnDate($staff, $dayDate)
                : (!$staff->isMinor && $this->employmentResolver->effectiveCountsAsQualifiedSpecialist($staff));

            $eligiblePresence[] = [
                'isQualifiedAdult' => $isQualifiedAdult,
                'isKeyHolder' => $staff->isKeyHolder,
                'intervals' => $intervals,
            ];
        }

        ksort($boundaryMap);
        $boundaries = array_values($boundaryMap);

        $minObservedStaff = \PHP_INT_MAX;
        $maxObservedStaff = 0;
        $minObservedQualifiedAdults = \PHP_INT_MAX;
        $allSlicesHaveKeyHolder = true;

        /** @var list<array{start: int, end: int, staff: int, qualified: int, keyHolder: bool, reason: string, isHardViolation: bool}> $rawIssues */
        $rawIssues = [];

        $boundaryCount = count($boundaries);
        for ($i = 0; $i < $boundaryCount - 1; ++$i) {
            $sliceStart = $boundaries[$i];
            $sliceEnd = $boundaries[$i + 1];
            if ($sliceEnd <= $sliceStart) {
                continue;
            }

            $presentStaff = 0;
            $presentQualifiedAdults = 0;
            $presentKeyHolders = 0;

            foreach ($eligiblePresence as $presence) {
                if (!$this->coversSlice($presence['intervals'], $sliceStart, $sliceEnd)) {
                    continue;
                }

                ++$presentStaff;
                if ($presence['isQualifiedAdult']) {
                    ++$presentQualifiedAdults;
                }
                if ($presence['isKeyHolder']) {
                    ++$presentKeyHolders;
                }
            }

            if ($presentStaff < $minObservedStaff) {
                $minObservedStaff = $presentStaff;
            }
            if ($presentStaff > $maxObservedStaff) {
                $maxObservedStaff = $presentStaff;
            }
            if ($presentQualifiedAdults < $minObservedQualifiedAdults) {
                $minObservedQualifiedAdults = $presentQualifiedAdults;
            }
            if ($presentKeyHolders < 1) {
                $allSlicesHaveKeyHolder = false;
            }

            $hardReasons = [];
            if ($presentStaff < $rule->minStaff) {
                $hardReasons[] = sprintf('%d statt mind. %d', $presentStaff, $rule->minStaff);
            }
            if ($rule->maxStaff !== null && $presentStaff > $rule->maxStaff) {
                $hardReasons[] = sprintf('%d statt max. %d', $presentStaff, $rule->maxStaff);
            }
            if ($presentQualifiedAdults < $rule->minQualifiedAdults) {
                $hardReasons[] = sprintf('%d statt mind. %d qual. Fach-/Ergaenzungskraft', $presentQualifiedAdults, $rule->minQualifiedAdults);
            }
            if ($rule->requireKeyHolder && $presentKeyHolders < 1) {
                $hardReasons[] = 'kein Schluesseltraeger';
            }

            if ($hardReasons !== []) {
                $rawIssues[] = [
                    'start' => $sliceStart,
                    'end' => $sliceEnd,
                    'staff' => $presentStaff,
                    'qualified' => $presentQualifiedAdults,
                    'keyHolder' => $presentKeyHolders >= 1,
                    'reason' => implode(', ', $hardReasons),
                    'isHardViolation' => true,
                ];
            } elseif ($rule->idealStaff !== null && $presentStaff < $rule->idealStaff) {
                $rawIssues[] = [
                    'start' => $sliceStart,
                    'end' => $sliceEnd,
                    'staff' => $presentStaff,
                    'qualified' => $presentQualifiedAdults,
                    'keyHolder' => $presentKeyHolders >= 1,
                    'reason' => sprintf('%d statt Ideal %d', $presentStaff, $rule->idealStaff),
                    'isHardViolation' => false,
                ];
            }
        }

        if ($minObservedStaff === \PHP_INT_MAX) {
            $minObservedStaff = 0;
        }
        if ($minObservedQualifiedAdults === \PHP_INT_MAX) {
            $minObservedQualifiedAdults = 0;
        }

        $isHardViolation = $minObservedStaff < $rule->minStaff
            || ($rule->maxStaff !== null && $maxObservedStaff > $rule->maxStaff)
            || $minObservedQualifiedAdults < $rule->minQualifiedAdults
            || ($rule->requireKeyHolder && !$allSlicesHaveKeyHolder);

        if ($isHardViolation) {
            $status = CoverageStatus::Violation;
        } elseif ($rule->idealStaff !== null && $minObservedStaff < $rule->idealStaff) {
            $status = CoverageStatus::BelowIdeal;
        } else {
            $status = CoverageStatus::Optimal;
        }

        $mergedIssues = $this->coalesceIssues($rawIssues);

        return new DayRuleCoverageFinding(
            ruleId: $rule->id,
            ruleName: $rule->name,
            areaId: $areaIdString,
            areaName: $areaName,
            dayOfWeek: $dayOfWeek,
            windowStartFormatted: $rule->startFormatted(),
            windowEndFormatted: $rule->endFormatted(),
            minStaff: $rule->minStaff,
            idealStaff: $rule->idealStaff,
            maxStaff: $rule->maxStaff,
            minQualifiedAdults: $rule->minQualifiedAdults,
            requireKeyHolder: $rule->requireKeyHolder,
            minObservedStaff: $minObservedStaff,
            maxObservedStaff: $maxObservedStaff,
            minObservedQualifiedAdults: $minObservedQualifiedAdults,
            keyHolderCovered: $allSlicesHaveKeyHolder,
            status: $status,
            issues: $mergedIssues,
        );
    }

    /**
     * @param list<array{start: int, end: int}> $intervals
     */
    private function coversSlice(array $intervals, int $sliceStart, int $sliceEnd): bool
    {
        foreach ($intervals as $interval) {
            if ($interval['start'] <= $sliceStart && $interval['end'] >= $sliceEnd) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{start: int, end: int, staff: int, qualified: int, keyHolder: bool, reason: string, isHardViolation: bool}> $rawIssues
     *
     * @return list<CoverageWindowIssue>
     */
    private function coalesceIssues(array $rawIssues): array
    {
        if ($rawIssues === []) {
            return [];
        }

        $merged = [];
        $current = $rawIssues[0];

        $count = count($rawIssues);
        for ($i = 1; $i < $count; ++$i) {
            $next = $rawIssues[$i];
            if (
                $current['end'] === $next['start']
                && $current['staff'] === $next['staff']
                && $current['qualified'] === $next['qualified']
                && $current['keyHolder'] === $next['keyHolder']
                && $current['reason'] === $next['reason']
                && $current['isHardViolation'] === $next['isHardViolation']
            ) {
                $current['end'] = $next['end'];
                continue;
            }

            $merged[] = $this->toWindowIssue($current);
            $current = $next;
        }

        $merged[] = $this->toWindowIssue($current);

        return $merged;
    }

    /**
     * @param array{start: int, end: int, staff: int, qualified: int, keyHolder: bool, reason: string, isHardViolation: bool} $item
     */
    private function toWindowIssue(array $item): CoverageWindowIssue
    {
        return new CoverageWindowIssue(
            startFormatted: $this->formatMinutes($item['start']),
            endFormatted: $this->formatMinutes($item['end']),
            observedStaff: $item['staff'],
            observedQualifiedAdults: $item['qualified'],
            keyHolderCovered: $item['keyHolder'],
            reason: $item['reason'],
            isHardViolation: $item['isHardViolation'],
        );
    }

    private function formatMinutes(int $totalMinutes): string
    {
        return sprintf('%02d:%02d', intdiv($totalMinutes, 60), $totalMinutes % 60);
    }
}
