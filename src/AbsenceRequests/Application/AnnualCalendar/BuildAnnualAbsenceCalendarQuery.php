<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\AnnualCalendar;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class BuildAnnualAbsenceCalendarQuery
{
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public int $year,
        public ?string $requestedAreaId = null,
    ) {
    }
}
