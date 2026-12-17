<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

final readonly class WeekCoverageReport
{
    /**
     * @param list<DayRuleCoverageFinding> $findings
     */
    public function __construct(
        public int $weekNumber,
        public int $violationCount,
        public int $belowIdealCount,
        public int $optimalCount,
        public int $holidaySkippedCount,
        public array $findings = [],
    ) {
    }

    public function hasActiveRules(): bool
    {
        return $this->findings !== [];
    }

    public function overallStatus(): CoverageStatus
    {
        if ($this->violationCount > 0) {
            return CoverageStatus::Violation;
        }

        if ($this->belowIdealCount > 0) {
            return CoverageStatus::BelowIdeal;
        }

        if ($this->optimalCount === 0 && $this->holidaySkippedCount > 0) {
            return CoverageStatus::HolidaySkipped;
        }

        return CoverageStatus::Optimal;
    }

    /**
     * @return array<int, list<DayRuleCoverageFinding>>
     */
    public function findingsByDay(): array
    {
        $grouped = [
            1 => [],
            2 => [],
            3 => [],
            4 => [],
            5 => [],
            6 => [],
            7 => [],
        ];

        foreach ($this->findings as $finding) {
            if (isset($grouped[$finding->dayOfWeek])) {
                $grouped[$finding->dayOfWeek][] = $finding;
            }
        }

        return $grouped;
    }

    public function dayStatus(int $dayOfWeek): CoverageStatus
    {
        $dayFindings = $this->findingsByDay()[$dayOfWeek] ?? [];
        if ($dayFindings === []) {
            return CoverageStatus::Optimal;
        }

        $hasBelowIdeal = false;
        $hasOptimal = false;
        $hasHoliday = false;

        foreach ($dayFindings as $finding) {
            if ($finding->status === CoverageStatus::Violation) {
                return CoverageStatus::Violation;
            }
            if ($finding->status === CoverageStatus::BelowIdeal) {
                $hasBelowIdeal = true;
            } elseif ($finding->status === CoverageStatus::Optimal) {
                $hasOptimal = true;
            } elseif ($finding->status === CoverageStatus::HolidaySkipped) {
                $hasHoliday = true;
            }
        }

        if ($hasBelowIdeal) {
            return CoverageStatus::BelowIdeal;
        }

        if (!$hasOptimal && $hasHoliday) {
            return CoverageStatus::HolidaySkipped;
        }

        return CoverageStatus::Optimal;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $dayStatuses = [];
        for ($day = 1; $day <= 7; ++$day) {
            $status = $this->dayStatus($day);
            $dayStatuses[(string) $day] = [
                'status' => $status->value,
                'label' => $status->label(),
            ];
        }

        $overall = $this->overallStatus();

        return [
            'weekNumber' => $this->weekNumber,
            'hasActiveRules' => $this->hasActiveRules(),
            'overallStatus' => $overall->value,
            'overallStatusLabel' => $overall->label(),
            'violationCount' => $this->violationCount,
            'belowIdealCount' => $this->belowIdealCount,
            'optimalCount' => $this->optimalCount,
            'holidaySkippedCount' => $this->holidaySkippedCount,
            'dayStatuses' => $dayStatuses,
            'findings' => array_map(
                static fn (DayRuleCoverageFinding $finding): array => $finding->toArray(),
                $this->findings,
            ),
        ];
    }
}
