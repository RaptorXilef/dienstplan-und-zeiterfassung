<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class CheckInBillingPrompt
{
    public function __construct(
        public bool $shouldPrompt,
        public string $plannedStartFormatted,
        public string $physicalStartFormatted,
        public int $deviationMinutes,
        public int $absoluteDeviationMinutes,
        public string $plannedShiftSummary,
        public string $promptMessage,
        public string $plannedOptionLabel,
        public string $physicalOptionLabel,
        public bool $isEarlyCheckIn = false,
    ) {
    }
}
