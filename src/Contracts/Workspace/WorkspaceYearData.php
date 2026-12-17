<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

/**
 * Immutable year-scoped operational workspace payload used to bundle multiple
 * planning years inside a single multi-year WorkspaceSnapshot / .zip archive.
 */
final readonly class WorkspaceYearData
{
    /**
     * @var list<StaffMemberRecord>
     */
    public array $staffMembers;

    /**
     * @var list<WeekScheduleRecord>
     */
    public array $weeks;

    /**
     * @param list<StaffMemberRecord>  $staffMembers
     * @param list<WeekScheduleRecord> $weeks
     */
    public function __construct(
        public int $planningYear,
        array $staffMembers = [],
        array $weeks = [],
        public ?AutomationConfigRecord $automationConfig = null,
    ) {
        if ($planningYear < WorkspaceSnapshot::MIN_PLANNING_YEAR || $planningYear > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new \InvalidArgumentException(sprintf('Planning year must be between %d and %d, got %d.', WorkspaceSnapshot::MIN_PLANNING_YEAR, WorkspaceSnapshot::MAX_PLANNING_YEAR, $planningYear));
        }

        $sortedStaff = $staffMembers;
        usort(
            $sortedStaff,
            static fn (StaffMemberRecord $left, StaffMemberRecord $right): int => [$left->sortOrder, $left->displayName, $left->id->toString()] <=> [$right->sortOrder, $right->displayName, $right->id->toString()],
        );

        $sortedWeeks = $weeks;
        usort(
            $sortedWeeks,
            static fn (WeekScheduleRecord $left, WeekScheduleRecord $right): int => $left->weekNumber <=> $right->weekNumber,
        );

        $this->staffMembers = $sortedStaff;
        $this->weeks = $sortedWeeks;
    }

    public static function fromSnapshot(WorkspaceSnapshot $snapshot): self
    {
        return new self(
            planningYear: $snapshot->planningYear,
            staffMembers: $snapshot->staffMembers,
            weeks: $snapshot->weeks,
            automationConfig: $snapshot->automationConfig,
        );
    }
}
