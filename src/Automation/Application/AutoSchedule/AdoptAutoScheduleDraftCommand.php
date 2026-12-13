<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class AdoptAutoScheduleDraftCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public string $draftId,
    ) {
    }
}
