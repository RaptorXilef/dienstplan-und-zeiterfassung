<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

/**
 * Companion read-only port for discovering all planning years that have stored
 * operational data for a facility across Database or FileZip session storage.
 */
interface MultiYearWorkspaceCatalogInterface
{
    /**
     * Returns all planning years with persisted/loaded workspace data for the facility,
     * sorted in ascending chronological order.
     *
     * @return list<int>
     */
    public function listAvailableYears(FacilityId $facilityId): array;

    /**
     * Returns true iff the given planning year actually has persisted/loaded operational
     * data (staff members, weeks, or automation config) of its own.
     */
    public function hasPersistedData(FacilityId $facilityId, int $planningYear): bool;
}
