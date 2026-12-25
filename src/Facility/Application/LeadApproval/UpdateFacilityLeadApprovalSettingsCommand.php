<?php

declare(strict_types=1);

namespace App\Facility\Application\LeadApproval;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

final readonly class UpdateFacilityLeadApprovalSettingsCommand
{
    /**
     * @param list<UserId> $approverUserIds
     */
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public FacilityId $facilityId,
        public bool $leadApprovalRequired,
        public array $approverUserIds,
    ) {
    }
}
