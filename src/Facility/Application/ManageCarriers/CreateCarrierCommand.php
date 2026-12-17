<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\SharedKernel\Domain\AnnualCutoffDate;

final readonly class CreateCarrierCommand
{
    public function __construct(
        public string $name,
        public ?string $shortCode = null,
        public ?string $loginDomainSuffix = null,
        public ?int $kioskPinRetentionDays = 30,
        public ?AnnualCutoffDate $annualSummaryCutoffDate = null,
    ) {
    }
}
