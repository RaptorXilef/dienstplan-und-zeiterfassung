<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class BuildFacilityDashboardQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
