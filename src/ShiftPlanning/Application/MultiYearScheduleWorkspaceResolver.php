<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\IsoWeek;

/**
 * Resolves multi-year workspace snapshots for continuous shift planning without single-year lock.
 *
 * - Navigating into a new year (e.g. KW 01/2027) before running Annual Rollover transparently
 *   carries forward the staff roster and automation config from the nearest existing year so
 *   planners can plan immediately without modifying facility settings.
 * - Loads all snapshots touched by the active AnnualSummaryPeriod so rolling balances carry across
 *   December -> January inside non-calendar periods such as a 31.07. Kita-Jahr.
 */
final readonly class MultiYearScheduleWorkspaceResolver
{
    public function __construct(
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
    ) {
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     *
     * @return ?array{
     *     snapshot: WorkspaceSnapshot,
     *     snapshotsByYear: array<int, WorkspaceSnapshot>,
     *     availableYears: list<int>,
     *     isDirty: bool,
     *     usedRosterFallback: bool,
     * }
     */
    public function resolveForWeek(
        FacilitySummary $facility,
        array $areas,
        IsoWeek $isoWeek,
        int $currentCalendarYear,
    ): ?array {
        $targetYear = $isoWeek->year;
        $period = $facility->annualSummaryCutoffDate->resolvePeriodForDate($isoWeek->thursday());
        $persistedYears = $this->workspaceCatalog?->listAvailableYears($facility->id) ?? [];

        $targetSnapshot = $this->workspaceRepository->load($facility->id, $targetYear);
        $fallbackSnapshot = null;

        $needsRosterFallback = $targetSnapshot === null || $targetSnapshot->staffMembers === [];
        if ($needsRosterFallback) {
            $fallbackSnapshot = $this->findNearestRosterSnapshot($facility, $targetYear, $persistedYears);
        }

        if ($targetSnapshot === null) {
            if ($fallbackSnapshot === null) {
                // No planning year data exists yet for this facility
                return null;
            }

            $samePeriod = in_array($fallbackSnapshot->planningYear, $period->involvedCalendarYears(), true);
            $targetSnapshot = new WorkspaceSnapshot(
                facilityId: $facility->id,
                planningYear: $targetYear,
                facilityName: $facility->name,
                facilityType: $facility->type,
                breakCalculationSetting: $facility->breakCalculationSetting,
                areas: $areas !== [] ? $areas : $fallbackSnapshot->areas,
                staffMembers: $this->cloneRosterForYear($fallbackSnapshot->staffMembers, $samePeriod),
                weeks: [],
                schemaVersion: WorkspaceSnapshot::CURRENT_SCHEMA_VERSION,
                automationConfig: $fallbackSnapshot->automationConfig,
                customQualifications: $facility->customQualifications,
                customKitaRoles: $facility->customKitaRoles,
            );
        } elseif ($targetSnapshot->staffMembers === [] && $fallbackSnapshot !== null) {
            $samePeriod = in_array($fallbackSnapshot->planningYear, $period->involvedCalendarYears(), true);
            $targetSnapshot = new WorkspaceSnapshot(
                facilityId: $targetSnapshot->facilityId,
                planningYear: $targetSnapshot->planningYear,
                facilityName: $targetSnapshot->facilityName,
                facilityType: $targetSnapshot->facilityType,
                breakCalculationSetting: $targetSnapshot->breakCalculationSetting,
                areas: $targetSnapshot->areas !== [] ? $targetSnapshot->areas : $areas,
                staffMembers: $this->cloneRosterForYear($fallbackSnapshot->staffMembers, $samePeriod),
                weeks: $targetSnapshot->weeks,
                schemaVersion: $targetSnapshot->schemaVersion,
                automationConfig: $targetSnapshot->automationConfig ?? $fallbackSnapshot->automationConfig,
                customQualifications: $targetSnapshot->customQualifications,
                customKitaRoles: $targetSnapshot->customKitaRoles,
                overtimeCredits: $targetSnapshot->overtimeCredits,
            );
        }

        $facilityPlanningSnapshot = null;
        if ($facility->planningYear !== $targetYear) {
            $facilityPlanningSnapshot = $fallbackSnapshot !== null && $fallbackSnapshot->planningYear === $facility->planningYear
                ? $fallbackSnapshot
                : (
                    ($this->workspaceCatalog === null || in_array($facility->planningYear, $persistedYears, true))
                        ? $this->workspaceRepository->load($facility->id, $facility->planningYear)
                        : null
                );

            if ($facilityPlanningSnapshot !== null && $facilityPlanningSnapshot->staffMembers !== []) {
                $samePeriod = in_array($facilityPlanningSnapshot->planningYear, $period->involvedCalendarYears(), true);
                $targetSnapshot = $this->mergeOverlappingStaffForWeek(
                    targetSnapshot: $targetSnapshot,
                    sourceRoster: $facilityPlanningSnapshot->staffMembers,
                    weekMondayIso: $isoWeek->monday()->format('Y-m-d'),
                    weekSundayIso: $isoWeek->sunday()->format('Y-m-d'),
                    preserveOpeningBalances: $samePeriod,
                );
            }
        }

        /** @var array<int, WorkspaceSnapshot> $snapshotsByYear */
        $snapshotsByYear = [
            $targetYear => $targetSnapshot,
        ];

        foreach ($period->involvedCalendarYears() as $periodYear) {
            if (isset($snapshotsByYear[$periodYear])) {
                continue;
            }
            $otherSnapshot = $facilityPlanningSnapshot !== null && $facilityPlanningSnapshot->planningYear === $periodYear
                ? $facilityPlanningSnapshot
                : $this->workspaceRepository->load($facility->id, $periodYear);
            if ($otherSnapshot !== null) {
                $snapshotsByYear[$periodYear] = $otherSnapshot;
            }
        }

        // O(1) cross-year previous-week load for ISO week 1 -> previous year's last ISO week rest-period check
        $previousIsoWeekYear = $isoWeek->previous()->year;
        if (
            !isset($snapshotsByYear[$previousIsoWeekYear])
            && $previousIsoWeekYear >= WorkspaceSnapshot::MIN_PLANNING_YEAR
        ) {
            $prevYearSnapshot = $this->workspaceRepository->load($facility->id, $previousIsoWeekYear);
            if ($prevYearSnapshot !== null) {
                $snapshotsByYear[$previousIsoWeekYear] = $prevYearSnapshot;
            }
        }

        // O(1) cross-year rolling 4-week fairness window load (W-3) for ISO weeks 2-3
        $fairnessWindowStartYear = $isoWeek->previous()->previous()->previous()->year;
        if (
            !isset($snapshotsByYear[$fairnessWindowStartYear])
            && $fairnessWindowStartYear >= WorkspaceSnapshot::MIN_PLANNING_YEAR
        ) {
            $fairnessYearSnapshot = $this->workspaceRepository->load($facility->id, $fairnessWindowStartYear);
            if ($fairnessYearSnapshot !== null) {
                $snapshotsByYear[$fairnessWindowStartYear] = $fairnessYearSnapshot;
            }
        }

        $isDirty = $this->workspaceRepository->isDirty($facility->id, $targetYear);

        return [
            'snapshot' => $targetSnapshot,
            'snapshotsByYear' => $snapshotsByYear,
            'availableYears' => $this->buildAvailableYears($persistedYears, $targetYear, $currentCalendarYear, $facility->planningYear),
            'isDirty' => $isDirty,
            'usedRosterFallback' => $needsRosterFallback,
        ];
    }

    /**
     * @param list<int> $persistedYears
     *
     * @return list<int>
     */
    public function buildAvailableYears(
        array $persistedYears,
        int $activeYear,
        int $currentCalendarYear,
        int $facilityPlanningYear,
    ): array {
        $years = $persistedYears;
        for ($y = $currentCalendarYear - 2; $y <= $currentCalendarYear + 2; ++$y) {
            $years[] = $y;
        }
        $years[] = $activeYear - 1;
        $years[] = $activeYear;
        $years[] = $activeYear + 1;
        $years[] = $facilityPlanningYear;

        $filtered = [];
        foreach ($years as $year) {
            if ($year >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                $filtered[$year] = $year;
            }
        }

        ksort($filtered);

        return array_values($filtered);
    }

    /**
     * @param list<int> $persistedYears
     */
    private function findNearestRosterSnapshot(
        FacilitySummary $facility,
        int $targetYear,
        array $persistedYears,
    ): ?WorkspaceSnapshot {
        $candidateYears = $persistedYears;
        if ($targetYear - 1 >= WorkspaceSnapshot::MIN_PLANNING_YEAR) {
            $candidateYears[] = $targetYear - 1;
        }
        $candidateYears[] = $facility->planningYear;
        if ($targetYear + 1 <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            $candidateYears[] = $targetYear + 1;
        }

        $uniqueCandidates = array_values(array_unique(array_filter(
            $candidateYears,
            static fn (int $y): bool => $y !== $targetYear
                && $y >= WorkspaceSnapshot::MIN_PLANNING_YEAR
                && $y <= WorkspaceSnapshot::MAX_PLANNING_YEAR,
        )));

        // Prefer closest prior year (< targetYear), then closest later year (> targetYear)
        $priorYears = array_values(array_filter($uniqueCandidates, static fn (int $y): bool => $y < $targetYear));
        rsort($priorYears);
        $laterYears = array_values(array_filter($uniqueCandidates, static fn (int $y): bool => $y > $targetYear));
        sort($laterYears);

        foreach ([...$priorYears, ...$laterYears] as $candidateYear) {
            $candidate = $this->workspaceRepository->load($facility->id, $candidateYear);
            if ($candidate !== null && $candidate->staffMembers !== []) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Merges staff members from the facility's planning year into a target-year snapshot
     * when their employment interval overlaps the requested ISO week [weekMondayIso..weekSundayIso].
     *
     * @param list<StaffMemberRecord> $sourceRoster
     */
    private function mergeOverlappingStaffForWeek(
        WorkspaceSnapshot $targetSnapshot,
        array $sourceRoster,
        string $weekMondayIso,
        string $weekSundayIso,
        bool $preserveOpeningBalances,
    ): WorkspaceSnapshot {
        $existingIds = [];
        foreach ($targetSnapshot->staffMembers as $member) {
            $existingIds[$member->id->toString()] = true;
        }

        $mergedStaff = $targetSnapshot->staffMembers;
        $added = false;
        foreach ($sourceRoster as $candidate) {
            if (isset($existingIds[$candidate->id->toString()])) {
                continue;
            }

            $overlapsWeek = ($candidate->entryDate === null || $candidate->entryDate <= $weekSundayIso)
                && ($candidate->exitDate === null || $candidate->exitDate >= $weekMondayIso);
            if (!$overlapsWeek) {
                continue;
            }

            $mergedStaff[] = $this->cloneMemberForYear($candidate, $preserveOpeningBalances);
            $added = true;
        }

        return $added ? $targetSnapshot->withStaffMembers($mergedStaff) : $targetSnapshot;
    }

    /**
     * @param list<StaffMemberRecord> $sourceRoster
     *
     * @return list<StaffMemberRecord>
     */
    private function cloneRosterForYear(array $sourceRoster, bool $preserveOpeningBalances): array
    {
        if ($preserveOpeningBalances) {
            return $sourceRoster;
        }

        return array_map(
            fn (StaffMemberRecord $member): StaffMemberRecord => $this->cloneMemberForYear($member, false),
            $sourceRoster,
        );
    }

    private function cloneMemberForYear(StaffMemberRecord $member, bool $preserveOpeningBalances): StaffMemberRecord
    {
        if ($preserveOpeningBalances) {
            return $member;
        }

        return $member->withOpeningBalances(
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: $member->azvDays,
            regenerationDays: $member->regenerationDays,
            sortOrder: $member->sortOrder,
        );
    }
}
