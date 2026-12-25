<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

/**
 * Companion read-only port for discovering all planning years that have stored
 * operational data for a facility in the database.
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
}
