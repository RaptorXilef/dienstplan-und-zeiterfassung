<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class CheckOutBillingOption
{
    public function __construct(
        public string $key,
        public BillingTimeChoice $startChoice,
        public BillingTimeChoice $endChoice,
        public string $startFormatted,
        public string $endFormatted,
        public string $rangeLabel,
        public string $description,
        public int $grossMinutes,
        public bool $exceedsPlannedShift,
        public bool $crossesStatutoryBreakThreshold,
        public bool $isDefault,
    ) {
    }
}
