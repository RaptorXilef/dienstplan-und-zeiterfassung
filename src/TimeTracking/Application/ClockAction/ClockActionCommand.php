<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\ClockAction;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\TimeTracking\Domain\PunchAction;

final readonly class ClockActionCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public PunchAction $action,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
