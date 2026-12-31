<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Overview;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;

final readonly class LoadFacilityTimeTrackingOverviewQuery
{
    public const string FILTER_ALL = 'all';
    public const string FILTER_PRESENT = 'present';
    public const string FILTER_EDITED = 'edited';
    public const string FILTER_PENDING = 'pending';
    public const string FILTER_DISPUTED = 'disputed';
    public const string FILTER_CONFIRMED = 'confirmed';

    public function __construct(
        public FacilityId $facilityId,
        public int $year,
        public int $month,
        public ?AreaId $selectedAreaId,
        public ?string $statusFilter,
        public AuthenticatedActorInterface $actor,
        public bool $showAcknowledgedAlerts = false,
    ) {
    }
}
