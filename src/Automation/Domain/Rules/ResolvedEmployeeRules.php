<?php

declare(strict_types=1);

namespace App\Automation\Domain\Rules;

use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\RuleTemplateRecord;

final readonly class ResolvedEmployeeRules
{
    /**
     * @param list<EffectiveRollingLimit> $hardRollingLimits
     * @param list<EffectiveRollingLimit> $softRollingLimits
     * @param list<int>                   $softBlockedWeekdays
     * @param list<string>                $preferredShiftTypeIds
     * @param list<RuleTemplateRecord>    $appliedTemplates
     * @param list<string>                $customRuleSummaries
     * @param list<string>                $effectiveSummaryLines
     * @param list<string>                $conflicts
     */
    public function __construct(
        public EmployeeSchedulingProfileRecord $effectiveProfile,
        public array $hardRollingLimits,
        public array $softRollingLimits,
        public array $softBlockedWeekdays,
        public array $preferredShiftTypeIds,
        public array $appliedTemplates,
        public array $customRuleSummaries,
        public array $effectiveSummaryLines,
        public array $conflicts,
        public bool $hasCustomRules,
    ) {
    }
}
