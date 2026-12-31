<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Overview;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\TimeTracking\Domain\TeamPresenceQualificationFilter;

final readonly class BuildTeamPresenceChartQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public ?string $dateIso,
        public TeamPresenceQualificationFilter $qualification,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
