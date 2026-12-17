<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Session;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class FileSessionOvertimeCreditRepository implements OvertimeCreditRepositoryInterface
{
    public function __construct(
        private FileSessionWorkspaceAdapter $fileSessionAdapter,
        private FacilityDirectoryInterface $facilityDirectory,
    ) {
    }

    public function findByFacility(
        FacilityId $facilityId,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
        ?StaffId $staffId = null,
    ): array {
        $years = $this->fileSessionAdapter->listAvailableYears($facilityId);
        if ($years === []) {
            return [];
        }

        $staffIdString = $staffId?->toString();
        /** @var array<string, OvertimeCreditRecord> $byId */
        $byId = [];

        foreach ($years as $year) {
            $snapshot = $this->fileSessionAdapter->load($facilityId, $year);
            if ($snapshot === null) {
                continue;
            }

            foreach ($snapshot->overtimeCredits as $credit) {
                if ($staffIdString !== null && $credit->staffId !== $staffIdString) {
                    continue;
                }
                if ($fromDateIso !== null && $credit->creditDate < $fromDateIso) {
                    continue;
                }
                if ($toDateIso !== null && $credit->creditDate > $toDateIso) {
                    continue;
                }
                $byId[$credit->id] = $credit;
            }
        }

        $records = array_values($byId);
        usort(
            $records,
            static fn (OvertimeCreditRecord $left, OvertimeCreditRecord $right): int => [$right->creditDate, $right->grantedAt->getTimestamp(), $left->id] <=> [$left->creditDate, $left->grantedAt->getTimestamp(), $right->id],
        );

        return $records;
    }

    public function findById(FacilityId $facilityId, string $creditId): ?OvertimeCreditRecord
    {
        foreach ($this->fileSessionAdapter->listAvailableYears($facilityId) as $year) {
            $snapshot = $this->fileSessionAdapter->load($facilityId, $year);
            if ($snapshot === null) {
                continue;
            }

            foreach ($snapshot->overtimeCredits as $credit) {
                if ($credit->id === $creditId) {
                    return $credit;
                }
            }
        }

        return null;
    }

    public function save(OvertimeCreditRecord $record): void
    {
        $facilityId = FacilityId::fromString($record->facilityId);
        $targetYear = $record->calendarYear();

        $snapshot = $this->fileSessionAdapter->load($facilityId, $targetYear);
        $snapshot ??= $this->createYearSnapshotFromNearestLoadedYear($facilityId, $targetYear);

        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facilityId, $targetYear);
        }

        $updated = [];
        $replaced = false;
        foreach ($snapshot->overtimeCredits as $existing) {
            if ($existing->id === $record->id) {
                $updated[] = $record;
                $replaced = true;
            } else {
                $updated[] = $existing;
            }
        }

        if (!$replaced) {
            $updated[] = $record;
        }

        $this->fileSessionAdapter->save($snapshot->withOvertimeCredits($updated));
    }

    private function createYearSnapshotFromNearestLoadedYear(FacilityId $facilityId, int $targetYear): ?WorkspaceSnapshot
    {
        $loadedYears = $this->fileSessionAdapter->listAvailableYears($facilityId);
        if ($loadedYears === []) {
            return null;
        }

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return null;
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facilityId);

        $nearestYear = $loadedYears[0];
        $minDiff = abs($nearestYear - $targetYear);
        foreach ($loadedYears as $year) {
            $diff = abs($year - $targetYear);
            if ($diff < $minDiff) {
                $minDiff = $diff;
                $nearestYear = $year;
            }
        }

        $sourceSnapshot = $this->fileSessionAdapter->load($facilityId, $nearestYear);
        if ($sourceSnapshot === null) {
            return null;
        }

        return new WorkspaceSnapshot(
            facilityId: $facility->id,
            planningYear: $targetYear,
            facilityName: $facility->name,
            facilityType: $facility->type,
            breakCalculationSetting: $facility->breakCalculationSetting,
            areas: $areas !== [] ? $areas : $sourceSnapshot->areas,
            staffMembers: $sourceSnapshot->staffMembers,
            weeks: [],
            schemaVersion: WorkspaceSnapshot::CURRENT_SCHEMA_VERSION,
            automationConfig: $sourceSnapshot->automationConfig,
            customQualifications: $facility->customQualifications,
            customKitaRoles: $facility->customKitaRoles,
        );
    }
}
