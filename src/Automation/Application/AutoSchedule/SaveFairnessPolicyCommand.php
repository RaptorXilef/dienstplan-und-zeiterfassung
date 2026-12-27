<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Contracts\Workspace\FairnessLimitRuleRecord;
use App\Contracts\Workspace\RollingRulePeriod;
use App\SharedKernel\Domain\FacilityId;

final readonly class SaveFairnessPolicyCommand
{
    /**
     * @param array<int, int>                $defaultMaxLateShiftsPerWeekdayInMonth
     * @param ?list<FairnessLimitRuleRecord> $limitRules
     */
    public function __construct(
        public FacilityId $facilityId,
        public int $defaultTargetLateShiftsPerWeek,
        public int $defaultMaxLateShiftsPerWeek,
        public int $maxFridayLateShiftsPerRollingWeeks,
        public int $fridayLateShiftRollingWindowWeeks,
        public string $earlyShiftTypeCode,
        public string $lateShiftTypeCode,
        public string $lateGapShiftTypeCode,
        public bool $enforceMinRestPeriod,
        public bool $enforceMaxDailyWorkTime,
        public ?int $defaultMaxLateShiftsPerMonth = null,
        public array $defaultMaxLateShiftsPerWeekdayInMonth = [],
        public ?int $defaultMaxEarlyShifts = null,
        public ?RollingRulePeriod $defaultEarlyShiftPeriod = null,
        public ?int $defaultMaxLateShiftsLimit = null,
        public ?RollingRulePeriod $defaultLateShiftPeriod = null,
        public ?RollingRulePeriod $fridayLateShiftPeriod = null,
        public ?array $limitRules = null,
    ) {
    }
}
