<?php

declare(strict_types=1);

namespace App\Automation\Domain\Rules;

use App\Contracts\Workspace\RollingRulePeriod;

final readonly class EffectiveRollingLimit
{
    public function __construct(
        public string $shiftTypeId,
        public int $maxCount,
        public RollingRulePeriod $period,
        public string $sourceLabel,
        public ?string $sourceTemplateId = null,
    ) {
    }
}
