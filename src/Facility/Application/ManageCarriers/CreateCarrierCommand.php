<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

final readonly class CreateCarrierCommand
{
    public function __construct(
        public string $name,
        public ?string $shortCode = null,
        public ?string $loginDomainSuffix = null,
        public ?int $kioskPinRetentionDays = 30,
        public ?AnnualCutoffDate $annualSummaryCutoffDate = null,
        public ?SchedulePublishEmailScope $schedulePublishEmailScope = null,
        public bool $allowFacilityScheduleEmailScopeOverride = true,
        public int $defaultMaxKarenzDaysPerYear = 3,
        public bool $defaultAzvEnabled = true,
        public bool $defaultRtEnabled = true,
        public bool $defaultBuEnabled = true,
        public bool $allowSystemMailFallback = false,
        public ?string $termOrgSingular = null,
        public ?string $termOrgPlural = null,
        public ?string $termRegionSingular = null,
        public ?string $termRegionPlural = null,
        public ?string $termUnitSingular = null,
        public ?string $termUnitPlural = null,
    ) {
    }
}
