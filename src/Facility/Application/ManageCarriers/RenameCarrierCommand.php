<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

final readonly class RenameCarrierCommand
{
    public function __construct(
        public CarrierId $carrierId,
        public string $name,
        public bool $updateLoginDomain = false,
        public ?string $shortCode = null,
        public ?string $loginDomainSuffix = null,
        public bool $updateKioskPinRetention = false,
        public ?int $kioskPinRetentionDays = 30,
        public bool $updateAnnualSummaryCutoff = false,
        public ?AnnualCutoffDate $annualSummaryCutoffDate = null,
        public bool $updateSchedulePublishEmailPolicy = false,
        public ?SchedulePublishEmailScope $schedulePublishEmailScope = null,
        public bool $allowFacilityScheduleEmailScopeOverride = true,
        public bool $updateDefaultMaxKarenzDays = false,
        public int $defaultMaxKarenzDaysPerYear = 3,
        public bool $updateDefaultOptionalAbsences = false,
        public bool $defaultAzvEnabled = true,
        public bool $defaultRtEnabled = true,
        public bool $defaultBuEnabled = true,
        public bool $updateAllowSystemMailFallback = false,
        public bool $allowSystemMailFallback = false,
        public bool $updateTerminology = false,
        public ?string $termOrgSingular = null,
        public ?string $termOrgPlural = null,
        public ?string $termRegionSingular = null,
        public ?string $termRegionPlural = null,
        public ?string $termUnitSingular = null,
        public ?string $termUnitPlural = null,
    ) {
    }
}
