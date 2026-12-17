<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class DelegatingOvertimeCreditRepository implements OvertimeCreditRepositoryInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private OvertimeCreditRepositoryInterface $databaseRepository,
        private OvertimeCreditRepositoryInterface $fileSessionRepository,
    ) {
    }

    public function findByFacility(
        FacilityId $facilityId,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
        ?StaffId $staffId = null,
    ): array {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if ($adapter === null) {
            return [];
        }

        return $adapter->findByFacility($facilityId, $fromDateIso, $toDateIso, $staffId);
    }

    public function findById(FacilityId $facilityId, string $creditId): ?OvertimeCreditRecord
    {
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if ($adapter === null) {
            return null;
        }

        return $adapter->findById($facilityId, $creditId);
    }

    public function save(OvertimeCreditRecord $record): void
    {
        $facilityId = FacilityId::fromString($record->facilityId);
        $adapter = $this->resolveAdapterOrNull($facilityId);
        if ($adapter === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facilityId, $record->calendarYear());
        }

        $adapter->save($record);
    }

    private function resolveAdapterOrNull(FacilityId $facilityId): ?OvertimeCreditRepositoryInterface
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return null;
        }

        return match ($facility->storageMode) {
            FacilityStorageMode::Database => $this->databaseRepository,
            FacilityStorageMode::FileZip => $this->fileSessionRepository,
        };
    }
}
