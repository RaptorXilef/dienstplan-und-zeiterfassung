<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\OvertimeCredits;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class RevokeOvertimeCreditCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $creditId,
        public string $revocationReason,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
