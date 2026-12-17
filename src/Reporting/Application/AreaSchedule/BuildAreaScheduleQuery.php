<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;

final readonly class BuildAreaScheduleQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public int $weekNumber,
        public ?AreaId $selectedAreaId,
        public AuthenticatedActorInterface $actor,
        public bool $useShortNames = false,
        public bool $showWeekend = false,
    ) {
    }
}
