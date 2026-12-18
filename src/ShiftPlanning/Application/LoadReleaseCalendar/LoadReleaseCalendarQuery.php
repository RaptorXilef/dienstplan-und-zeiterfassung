<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadReleaseCalendar;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class LoadReleaseCalendarQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
