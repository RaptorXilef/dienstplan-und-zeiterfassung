<?php

declare(strict_types=1);

namespace App\Reporting\Application\Projection;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AnnualSummaryPeriod;
use App\SharedKernel\Domain\IsoWeek;

/**
 * Resolves multi-year workspace snapshots for Reporting views, Annual Summary, and Year Rollover.
 */
final readonly class MultiYearReportingWorkspaceResolver
{
    public function __construct(
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
    ) {
    }

    /**
     * Resolves all snapshots required to project an AnnualSummaryPeriod (one calendar year for 31.12.
     * or two calendar years for mid-year cut-offs like 31.07. Kita-Jahr).
     *
     * @param list<FacilityAreaSummary> $areas
     *
     * @return ?array{
     *     primarySnapshot: WorkspaceSnapshot,
     *     snapshotsByYear: array<int, WorkspaceSnapshot>,
     *     isDirty: bool,
     * }
     */
    public function resolveForPeriod(
        FacilitySummary $facility,
        array $areas,
        AnnualSummaryPeriod $period,
    ): ?array {
        $involvedYears = $period->involvedCalendarYears();
        $persistedYears = $this->workspaceCatalog?->listAvailableYears($facility->id) ?? [];

        /** @var array<int, WorkspaceSnapshot> $snapshotsByYear */
        $snapshotsByYear = [];
        $anyLoaded = false;

        foreach ($involvedYears as $year) {
            $loaded = $this->workspaceRepository->load($facility->id, $year);
            if ($loaded !== null) {
                $snapshotsByYear[$year] = $loaded;
                $anyLoaded = true;
            }
        }

        // Determine primary staff roster snapshot deterministically anchored on period startYear
        // so creating the next calendar year mid-period (e.g. 2026 during a 2025/2026 Kita-Jahr)
        // never alters opening balances or invalidates already-signed Aug-Dec EES timesheets.
        $primarySnapshot = null;
        $startYear = $period->startYear();
        $startYearSnapshot = $snapshotsByYear[$startYear] ?? null;
        $endYearSnapshot = $snapshotsByYear[$period->endYear] ?? null;

        if ($startYearSnapshot !== null && $startYearSnapshot->staffMembers !== []) {
            $primarySnapshot = $startYearSnapshot;
            if ($period->endYear !== $startYear && $endYearSnapshot !== null && $endYearSnapshot->staffMembers !== []) {
                $existingIds = [];
                foreach ($primarySnapshot->staffMembers as $member) {
                    $existingIds[$member->id->toString()] = true;
                }
                $mergedStaff = $primarySnapshot->staffMembers;
                foreach ($endYearSnapshot->staffMembers as $endYearMember) {
                    if (!isset($existingIds[$endYearMember->id->toString()])) {
                        $mergedStaff[] = $endYearMember;
                    }
                }
                if (count($mergedStaff) > count($primarySnapshot->staffMembers)) {
                    $primarySnapshot = $primarySnapshot->withStaffMembers($mergedStaff);
                }
            }
        } elseif ($endYearSnapshot !== null && $endYearSnapshot->staffMembers !== []) {
            $primarySnapshot = $endYearSnapshot;
        }

        if ($primarySnapshot === null) {
            foreach ($involvedYears as $year) {
                $candidate = $snapshotsByYear[$year] ?? null;
                if ($candidate !== null && $candidate->staffMembers !== []) {
                    $primarySnapshot = $candidate;
                    break;
                }
            }
        }

        if ($primarySnapshot === null) {
            $fallback = $this->findNearestRosterSnapshot($facility, $period->endYear, $persistedYears);
            if ($fallback !== null) {
                $samePeriod = in_array($fallback->planningYear, $involvedYears, true);
                $primarySnapshot = new WorkspaceSnapshot(
                    facilityId: $facility->id,
                    planningYear: $period->endYear,
                    facilityName: $facility->name,
                    facilityType: $facility->type,
                    breakCalculationSetting: $facility->breakCalculationSetting,
                    areas: $areas !== [] ? $areas : $fallback->areas,
                    staffMembers: $this->cloneRosterForYear($fallback->staffMembers, $samePeriod),
                    weeks: $endYearSnapshot !== null ? $endYearSnapshot->weeks : [],
                    schemaVersion: WorkspaceSnapshot::CURRENT_SCHEMA_VERSION,
                    automationConfig: $endYearSnapshot !== null ? $endYearSnapshot->automationConfig : $fallback->automationConfig,
                    customQualifications: $facility->customQualifications,
                    customKitaRoles: $facility->customKitaRoles,
                    overtimeCredits: $endYearSnapshot !== null ? $endYearSnapshot->overtimeCredits : [],
                );
                $anyLoaded = true;
            } elseif ($endYearSnapshot !== null) {
                $primarySnapshot = $endYearSnapshot;
            }
        }

        if (!$anyLoaded || $primarySnapshot === null) {
            return null;
        }

        // Load adjacent ISO-week boundary year snapshots (read-only) when period start/end dates
        // fall inside an ISO week owned by an adjacent ISO year (e.g. 2027-01-01 in 2026-W53).
        $boundaryYears = [
            IsoWeek::fromDate($period->startDate)->year,
            IsoWeek::fromDate($period->endDate)->year,
        ];
        foreach ($boundaryYears as $boundaryYear) {
            if (
                !isset($snapshotsByYear[$boundaryYear])
                && $boundaryYear >= WorkspaceSnapshot::MIN_PLANNING_YEAR
                && $boundaryYear <= WorkspaceSnapshot::MAX_PLANNING_YEAR
            ) {
                $boundarySnapshot = $this->workspaceRepository->load($facility->id, $boundaryYear);
                if ($boundarySnapshot !== null) {
                    $snapshotsByYear[$boundaryYear] = $boundarySnapshot;
                }
            }
        }

        $isDirty = false;
        foreach ($involvedYears as $year) {
            if ($this->workspaceRepository->isDirty($facility->id, $year)) {
                $isDirty = true;
                break;
            }
        }

        return [
            'primarySnapshot' => $primarySnapshot,
            'snapshotsByYear' => $snapshotsByYear,
            'isDirty' => $isDirty,
        ];
    }

    /**
     * Resolves a single-year snapshot (falling back to nearest roster if the requested year
     * has no own staff rows yet).
     *
     * @param list<FacilityAreaSummary> $areas
     */
    public function resolveForYear(
        FacilitySummary $facility,
        array $areas,
        int $targetYear,
    ): ?WorkspaceSnapshot {
        $snapshot = $this->workspaceRepository->load($facility->id, $targetYear);
        if ($snapshot !== null && $snapshot->staffMembers !== []) {
            return $snapshot;
        }

        $persistedYears = $this->workspaceCatalog?->listAvailableYears($facility->id) ?? [];
        $fallback = $this->findNearestRosterSnapshot($facility, $targetYear, $persistedYears);

        if ($snapshot === null) {
            if ($fallback === null) {
                return null;
            }

            return new WorkspaceSnapshot(
                facilityId: $facility->id,
                planningYear: $targetYear,
                facilityName: $facility->name,
                facilityType: $facility->type,
                breakCalculationSetting: $facility->breakCalculationSetting,
                areas: $areas !== [] ? $areas : $fallback->areas,
                staffMembers: $this->cloneRosterForYear($fallback->staffMembers, false),
                weeks: [],
                schemaVersion: WorkspaceSnapshot::CURRENT_SCHEMA_VERSION,
                automationConfig: $fallback->automationConfig,
                customQualifications: $facility->customQualifications,
                customKitaRoles: $facility->customKitaRoles,
            );
        }

        if ($fallback === null) {
            return $snapshot;
        }

        return new WorkspaceSnapshot(
            facilityId: $snapshot->facilityId,
            planningYear: $snapshot->planningYear,
            facilityName: $snapshot->facilityName,
            facilityType: $snapshot->facilityType,
            breakCalculationSetting: $snapshot->breakCalculationSetting,
            areas: $snapshot->areas !== [] ? $snapshot->areas : $areas,
            staffMembers: $this->cloneRosterForYear($fallback->staffMembers, false),
            weeks: $snapshot->weeks,
            schemaVersion: $snapshot->schemaVersion,
            automationConfig: $snapshot->automationConfig ?? $fallback->automationConfig,
            customQualifications: $snapshot->customQualifications,
            customKitaRoles: $snapshot->customKitaRoles,
            overtimeCredits: $snapshot->overtimeCredits,
        );
    }

    /**
     * @return list<int>
     */
    public function buildAvailableYears(
        FacilitySummary $facility,
        int $activeYear,
        int $currentCalendarYear,
    ): array {
        $years = $this->workspaceCatalog?->listAvailableYears($facility->id) ?? [];
        for ($y = $currentCalendarYear - 2; $y <= $currentCalendarYear + 2; ++$y) {
            $years[] = $y;
        }
        $years[] = $activeYear - 1;
        $years[] = $activeYear;
        $years[] = $activeYear + 1;
        $years[] = $facility->planningYear;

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
            static fn (StaffMemberRecord $member): StaffMemberRecord => $member->withOpeningBalances(
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: $member->azvDays,
                regenerationDays: $member->regenerationDays,
                sortOrder: $member->sortOrder,
            ),
            $sourceRoster,
        );
    }
}
