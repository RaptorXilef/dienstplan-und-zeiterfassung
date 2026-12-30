<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\ManageQuotaRules;

use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class SaveQuotaRuleCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public ?string $ruleId,
        public string $name,
        public ?string $startDateIso,
        public ?string $endDateIso,
        public ?int $maxPerArea,
        public ?int $maxPerFacility,
        public bool $isActive,
        public AuthenticatedActorInterface $actor,
        public string $scope = QuotaRuleDefinition::SCOPE_LEGACY_COMBINED,
        public ?string $targetAreaId = null,
    ) {
    }
}
