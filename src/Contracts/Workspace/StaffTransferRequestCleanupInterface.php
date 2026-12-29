<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface StaffTransferRequestCleanupInterface
{
    /**
     * Cancels or closes open future requests in the source facility for a staff member
     * who is permanently transferred as of $effectiveDateIso (YYYY-MM-DD).
     * Must never alter historical records dated strictly before $effectiveDateIso.
     *
     * @return int Number of affected/cancelled requests
     */
    public function handleSourceFacilityTransfer(
        FacilityId $sourceFacilityId,
        StaffId $sourceStaffId,
        string $effectiveDateIso,
        AuthenticatedActorInterface $actor,
    ): int;
}
