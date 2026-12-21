<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RemoteWork;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class SubmitRemoteWorkRequestCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public ?string $reason,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
