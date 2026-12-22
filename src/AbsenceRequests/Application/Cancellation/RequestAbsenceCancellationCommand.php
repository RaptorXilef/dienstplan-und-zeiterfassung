<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Cancellation;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class RequestAbsenceCancellationCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $requestId,
        public ?string $reason,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
