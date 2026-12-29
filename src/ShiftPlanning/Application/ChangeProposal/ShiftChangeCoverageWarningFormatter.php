<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\ChangeProposal;

use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Automation\StaffingCoverageEvaluatorInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\IsoWeek;

/**
 * Evaluates staffing coverage on a simulated post-change week and formats a clear
 * non-blocking German warning summary whenever any staffing rule is violated.
 */
final readonly class ShiftChangeCoverageWarningFormatter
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

    public function __construct(
        private ?StaffingCoverageEvaluatorInterface $coverageEvaluator = null,
    ) {
    }

    public function evaluateWarningForDate(
        WorkspaceSnapshot $simulatedSnapshot,
        \DateTimeImmutable $workDate,
    ): ?string {
        if ($this->coverageEvaluator === null) {
            return null;
        }

        $rules = $simulatedSnapshot->automationConfig->staffingRules ?? [];
        if ($rules === []) {
            return null;
        }

        $isoWeek = IsoWeek::fromDate($workDate);
        $targetDayOfWeek = (int) $workDate->format('N');

        $targetWeek = null;
        foreach ($simulatedSnapshot->weeks as $week) {
            if ($week->weekNumber === $isoWeek->week) {
                $targetWeek = $week;
                break;
            }
        }
        $targetWeek ??= new WeekScheduleRecord($isoWeek->week);

        $areaNamesById = [];
        foreach ($simulatedSnapshot->areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $report = $this->coverageEvaluator->evaluate(
            weekSchedule: $targetWeek,
            staffMembers: $simulatedSnapshot->staffMembers,
            rules: $rules,
            areaNamesById: $areaNamesById,
            planningYear: $isoWeek->year,
        );

        if ($report->violationCount === 0) {
            return null;
        }

        $parts = [];
        foreach ($report->findings as $finding) {
            if ($finding->status !== CoverageStatus::Violation || $finding->dayOfWeek !== $targetDayOfWeek) {
                continue;
            }

            $issueTexts = [];
            foreach ($finding->issues as $issue) {
                $issueTexts[] = $issue->formatSummary();
            }

            $parts[] = sprintf(
                '%s %s (%s, %s): %s',
                self::WEEKDAY_LABELS[$finding->dayOfWeek],
                $finding->ruleName,
                $finding->scopeLabel(),
                $finding->timeRangeLabel(),
                $issueTexts !== [] ? implode(', ', $issueTexts) : 'Mindestbesetzung unterschritten',
            );
        }

        if ($parts === []) {
            return null;
        }

        return 'Besetzungshinweis (nicht blockierend): '.implode(' | ', $parts);
    }
}
