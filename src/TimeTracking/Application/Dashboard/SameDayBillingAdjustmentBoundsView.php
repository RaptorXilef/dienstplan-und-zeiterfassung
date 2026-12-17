<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Dashboard;

final readonly class SameDayBillingAdjustmentBoundsView
{
    public function __construct(
        public string $physicalCheckInLabel,
        public string $currentBillingStartLabel,
        public string $minStartTime,
        public string $maxStartTime,
        public bool $canAdjustEnd,
        public ?string $physicalCheckOutLabel = null,
        public ?string $currentBillingEndLabel = null,
        public ?string $minEndTime = null,
        public ?string $maxEndTime = null,
    ) {
    }
}
