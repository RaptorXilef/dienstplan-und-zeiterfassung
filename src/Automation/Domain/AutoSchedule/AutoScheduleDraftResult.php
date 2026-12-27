<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

use App\Automation\Domain\ApplyConflictMode;
use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;

final readonly class AutoScheduleDraftResult
{
    /**
     * @param list<AutoScheduleDraftWeek> $weeks
     */
    public function __construct(
        public int $planningYear,
        public int $fromWeek,
        public int $toWeek,
        public ApplyConflictMode $conflictMode,
        public array $weeks,
        public AutoScheduleDiagnostics $diagnostics,
        public int $variationSeed = 0,
        public bool $includeWeekend = false,
        public AutoPlanningMode $planningMode = AutoPlanningMode::Rules,
    ) {
    }

    public function applyToSnapshot(WorkspaceSnapshot $snapshot): WorkspaceSnapshot
    {
        /** @var array<int, WeekScheduleRecord> $weeksByNumber */
        $weeksByNumber = [];
        foreach ($snapshot->weeks as $existingWeek) {
            $weeksByNumber[$existingWeek->weekNumber] = $existingWeek;
        }

        foreach ($this->weeks as $draftWeek) {
            $weeksByNumber[$draftWeek->weekNumber] = $draftWeek->schedule;
        }

        return $snapshot->withWeeks(array_values($weeksByNumber));
    }

    public function totalViolationCount(): int
    {
        $total = 0;
        foreach ($this->weeks as $week) {
            $total += $week->coverageReport->violationCount;
        }

        return $total;
    }

    public function totalBelowIdealCount(): int
    {
        $total = 0;
        foreach ($this->weeks as $week) {
            $total += $week->coverageReport->belowIdealCount;
        }

        return $total;
    }

    public function totalOptimalCount(): int
    {
        $total = 0;
        foreach ($this->weeks as $week) {
            $total += $week->coverageReport->optimalCount;
        }

        return $total;
    }

    public function overallStatus(): CoverageStatus
    {
        if ($this->totalViolationCount() > 0) {
            return CoverageStatus::Violation;
        }

        if ($this->totalBelowIdealCount() > 0) {
            return CoverageStatus::BelowIdeal;
        }

        return CoverageStatus::Optimal;
    }
}
