<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

final readonly class CarrierSummary
{
    public function __construct(
        public CarrierId $id,
        public string $name,
        public ?string $shortCode = null,
        public ?string $loginDomainSuffix = null,
        public ?int $kioskPinRetentionDays = 30,
        public AnnualCutoffDate $annualSummaryCutoffDate = new AnnualCutoffDate(),
        public SchedulePublishEmailScope $schedulePublishEmailScope = SchedulePublishEmailScope::OwnOnly,
        public bool $allowFacilityScheduleEmailScopeOverride = true,
        public int $defaultMaxKarenzDaysPerYear = 3,
        public bool $defaultAzvEnabled = true,
        public bool $defaultRtEnabled = true,
        public bool $defaultBuEnabled = true,
        public bool $allowSystemMailFallback = false,
        public ?OrganizationTerminology $terminology = null,
        public bool $hasLogo = false,
        public ?\DateTimeImmutable $logoUpdatedAt = null,
        public BrandLogoPlacementOrder $logoPlacementOrder = BrandLogoPlacementOrder::CarrierLeft,
        public bool $eesVisibleToCarrier = true,
        public bool $eesVisibleToRegionalLead = false,
        public bool $eesVisibleToFacilityLead = false,
    ) {
    }

    public function logoVersion(): ?int
    {
        return $this->logoUpdatedAt?->getTimestamp();
    }

    public function effectiveTerminology(): OrganizationTerminology
    {
        return $this->terminology ?? OrganizationTerminology::default();
    }

    public function loginDomain(): ?string
    {
        if ($this->shortCode === null || trim($this->shortCode) === '') {
            return null;
        }

        $suffix = $this->loginDomainSuffix !== null && trim($this->loginDomainSuffix) !== ''
            ? $this->loginDomainSuffix
            : 'de';

        return sprintf('%s.%s', $this->shortCode, $suffix);
    }
}
