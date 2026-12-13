<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\ManageQuotaRules;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class DeleteQuotaRuleCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $ruleId,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
