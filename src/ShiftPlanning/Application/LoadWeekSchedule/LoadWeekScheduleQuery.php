<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadWeekSchedule;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;

final readonly class LoadWeekScheduleQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public int $weekNumber,
        public AuthenticatedActorInterface $actor,
        public ?AreaId $areaId = null,
        public ?int $requestedDetailLevel = null,
        public bool $requestedShowWeekend = false,
        public bool $personalHomeOnly = false,
    ) {
    }
}
