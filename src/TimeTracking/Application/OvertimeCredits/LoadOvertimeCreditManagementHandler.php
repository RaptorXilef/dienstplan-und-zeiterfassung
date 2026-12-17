<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\OvertimeCredits;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\Minutes;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;

final readonly class LoadOvertimeCreditManagementHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private OvertimeCreditRepositoryInterface $overtimeCreditRepository,
        private ClockInterface $clock,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
    ) {
    }

    public function handle(LoadOvertimeCreditManagementQuery $query): OvertimeCreditManagementView
    {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageOvertimeCredits($query->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Keine Berechtigung zur Verwaltung manueller Mehrzeit-Gutschriften.');
        }

        $today = $this->clock->today();
        $cutoff = $facility->annualSummaryCutoffDate;
        $currentPeriod = $cutoff->resolvePeriodForDate($today);

        $selectedEndYear = $query->requestedEndYear ?? $currentPeriod->endYear;
        if ($selectedEndYear < WorkspaceSnapshot::MIN_PLANNING_YEAR || $selectedEndYear > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            $selectedEndYear = $currentPeriod->endYear;
        }
        $period = $cutoff->resolvePeriodByEndYear($selectedEndYear);

        $availableYears = $this->workspaceCatalog?->listAvailableYears($facility->id) ?? [];
        $currentCalendarYear = (int) $today->format('Y');
        $yearCandidates = [
            ...$availableYears,
            $currentPeriod->endYear - 1,
            $currentPeriod->endYear,
            $currentPeriod->endYear + 1,
            $currentCalendarYear,
            $facility->planningYear,
            $selectedEndYear,
        ];
        $yearSet = [];
        foreach ($yearCandidates as $y) {
            if ($y >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $y <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                $yearSet[$y] = $y;
            }
        }
        ksort($yearSet);

        $availablePeriods = [];
        foreach ($yearSet as $endYear) {
            $p = $cutoff->resolvePeriodByEndYear($endYear);
            $availablePeriods[] = [
                'endYear' => $endYear,
                'periodKey' => $p->periodKey,
                'displayLabel' => $p->displayLabel,
            ];
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($areas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $isFileZip = $facility->storageMode === FacilityStorageMode::FileZip;
        $workspaceLoaded = !$isFileZip || $availableYears !== [];
        $isDirty = false;
        if ($isFileZip) {
            foreach ($availableYears as $loadedYear) {
                if ($this->workspaceRepository->isDirty($facility->id, $loadedYear)) {
                    $isDirty = true;
                    break;
                }
            }
        }

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        $yearsToInspect = array_values(array_unique([
            ...array_reverse($period->involvedCalendarYears()),
            $facility->planningYear,
            ...array_reverse($availableYears),
        ]));
        foreach ($yearsToInspect as $year) {
            $snapshot = $this->workspaceRepository->load($facility->id, $year);
            if ($snapshot === null) {
                continue;
            }
            $workspaceLoaded = true;
            foreach ($snapshot->staffMembers as $member) {
                $memberId = $member->id->toString();
                $staffById[$memberId] ??= $member;
            }
        }

        $staffList = array_values($staffById);
        usort(
            $staffList,
            static fn (StaffMemberRecord $left, StaffMemberRecord $right): int => [$left->isActive ? 0 : 1, $left->sortOrder, $left->displayName] <=> [$right->isActive ? 0 : 1, $right->sortOrder, $right->displayName],
        );

        $staffOptions = [];
        foreach ($staffList as $member) {
            $staffOptions[] = [
                'id' => $member->id->toString(),
                'displayName' => $member->displayName,
                'areaName' => $member->areaId !== null ? ($areaNamesById[$member->areaId->toString()] ?? null) : null,
                'isActive' => $member->isActive,
            ];
        }

        $records = $this->overtimeCreditRepository->findByFacility(
            facilityId: $facility->id,
            fromDateIso: $period->startIso(),
            toDateIso: $period->endIso(),
            staffId: $query->selectedStaffId,
        );

        $displayTimezone = new \DateTimeZone('Europe/Berlin');
        $creditViews = [];
        $activeCount = 0;
        $revokedCount = 0;
        $activeTotalMinutes = 0;

        foreach ($records as $record) {
            $staffName = $staffById[$record->staffId]->displayName ?? 'Unbekannte/r Mitarbeiter/in';
            if ($record->isActive()) {
                ++$activeCount;
                $activeTotalMinutes += $record->minutes;
            } else {
                ++$revokedCount;
            }

            $creditViews[] = OvertimeCreditItemView::fromRecord($record, $staffName, $displayTimezone);
        }

        $activeTotal = Minutes::fromInt($activeTotalMinutes);
        $todayIso = $today->format('Y-m-d');
        $defaultCreditDateIso = ($todayIso >= $period->startIso() && $todayIso <= $period->endIso())
            ? $todayIso
            : $period->endIso();

        return new OvertimeCreditManagementView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            storageMode: $facility->storageMode,
            workspaceLoaded: $workspaceLoaded,
            isDirty: $isDirty,
            selectedEndYear: $period->endYear,
            periodKey: $period->periodKey,
            periodDisplayLabel: $period->displayLabel,
            periodStartIso: $period->startIso(),
            periodEndIso: $period->endIso(),
            cutoffDateLabel: $cutoff->formatGerman(),
            selectedStaffId: $query->selectedStaffId?->toString(),
            defaultCreditDateIso: $defaultCreditDateIso,
            staffOptions: $staffOptions,
            availablePeriods: $availablePeriods,
            credits: $creditViews,
            activeCount: $activeCount,
            revokedCount: $revokedCount,
            activeTotalMinutes: $activeTotal->toInt(),
            activeTotalFormatted: $activeTotal->formatSigned(),
            activeTotalDecimal: $activeTotal->toDecimalHours(2),
            timeTrackingEnabled: $facility->timeTrackingEnabled && $facility->storageMode === FacilityStorageMode::Database,
        );
    }
}
