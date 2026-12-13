<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\CancelOwnAbsenceRequest;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class CancelOwnAbsenceRequestCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $requestId,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
