<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class BuildPersonalCalendarMonthQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public int $month,
        public StaffId $staffId,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
