<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;

final readonly class DelegatingWorkspaceRepository implements PlanningWorkspaceRepositoryInterface, MultiYearWorkspaceCatalogInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $databaseAdapter,
        private PlanningWorkspaceRepositoryInterface $fileSessionAdapter,
    ) {
    }

    public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
    {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if ($adapter === null) {
            return null;
        }

        return $adapter->load($facilityId, $planningYear);
    }

    public function save(WorkspaceSnapshot $snapshot): void
    {
        $adapter = $this->resolveAdapterOrNull($snapshot->facilityId);
        if ($adapter === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($snapshot->facilityId, $snapshot->planningYear);
        }

        $adapter->save($snapshot);
    }

    public function delete(FacilityId $facilityId, int $planningYear): void
    {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if ($adapter === null) {
            return;
        }

        $adapter->delete($facilityId, $planningYear);
    }

    public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
    {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if ($adapter === null) {
            return false;
        }

        return $adapter->hasWorkspace($facilityId, $planningYear);
    }

    public function isDirty(FacilityId $facilityId, int $planningYear): bool
    {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if ($adapter === null) {
            return false;
        }

        return $adapter->isDirty($facilityId, $planningYear);
    }

    public function listAvailableYears(FacilityId $facilityId): array
    {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if (!$adapter instanceof MultiYearWorkspaceCatalogInterface) {
            return [];
        }

        return $adapter->listAvailableYears($facilityId);
    }

    public function hasPersistedData(FacilityId $facilityId, int $planningYear): bool
    {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if (!$adapter instanceof MultiYearWorkspaceCatalogInterface) {
            return false;
        }

        return $adapter->hasPersistedData($facilityId, $planningYear);
    }

    private function resolveAdapterOrNull(FacilityId $facilityId): ?PlanningWorkspaceRepositoryInterface
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return null;
        }

        return match ($facility->storageMode) {
            FacilityStorageMode::Database => $this->databaseAdapter,
            FacilityStorageMode::FileZip => $this->fileSessionAdapter,
        };
    }
}
