<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class LoadAbsenceRequestsHubQuery
{
    public const string TAB_REQUESTS = 'requests';
    public const string TAB_APPROVALS = 'approvals';
    public const string TAB_CALENDAR = 'calendar';
    public const string TAB_QUOTAS = 'quotas';
    public const string TAB_SICK_LEAVE = 'sick_leave';

    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public ?string $requestedTab = null,
        public ?string $capacityMonth = null,
        public ?int $capacityYear = null,
        public ?string $calendarAreaId = null,
    ) {
    }
}
