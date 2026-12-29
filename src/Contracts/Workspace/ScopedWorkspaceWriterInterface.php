<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

/**
 * Scoped write port for mutating specific parts of a planning year (weeks, staff roster,
 * automation config, or fallback year bootstrap) without overwriting concurrent edits to
 * unrelated weeks or workspace metadata.
 */
interface ScopedWorkspaceWriterInterface extends WeekScopedWorkspaceRepositoryInterface
{
    /**
     * @param list<WeekScheduleRecord> $weeks
     */
    public function saveWeeks(FacilityId $facilityId, int $planningYear, array $weeks): void;

    /**
     * Initializes a planning year's roster (and optional automation config) only if no staff
     * members exist yet for the given facility and year. Returns true if initialized.
     *
     * @param list<StaffMemberRecord> $staffMembers
     */
    public function initializeYearIfEmpty(
        FacilityId $facilityId,
        int $planningYear,
        array $staffMembers,
        ?AutomationConfigRecord $automationConfig = null,
    ): bool;

    /**
     * Atomically initializes a fallback planning year if still empty and persists or deletes
     * the target ISO week in a single transaction.
     *
     * @param list<StaffMemberRecord> $fallbackStaffMembers
     */
    public function saveWeekWithRosterFallback(
        FacilityId $facilityId,
        int $planningYear,
        WeekScheduleRecord $week,
        bool $shouldPersistWeek,
        array $fallbackStaffMembers,
        ?AutomationConfigRecord $fallbackAutomationConfig = null,
    ): void;

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    public function saveStaffMembers(FacilityId $facilityId, int $planningYear, array $staffMembers): void;

    public function deleteStaffMemberFromYear(FacilityId $facilityId, int $planningYear, StaffId $staffId): void;

    public function saveAutomationConfig(
        FacilityId $facilityId,
        int $planningYear,
        ?AutomationConfigRecord $automationConfig,
    ): void;
}
