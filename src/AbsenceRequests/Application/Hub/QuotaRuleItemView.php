<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\QuotaRuleDefinition;

final readonly class QuotaRuleItemView
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $startDateIso,
        public ?string $endDateIso,
        public string $periodLabel,
        public bool $isDefaultRule,
        public ?int $maxPerArea,
        public ?int $maxPerFacility,
        public bool $isActive,
        public string $scope = QuotaRuleDefinition::SCOPE_LEGACY_COMBINED,
        public ?string $targetAreaId = null,
        public ?string $targetAreaName = null,
        public string $tierLabel = 'Kombi (Bestandsregel)',
    ) {
    }
}
