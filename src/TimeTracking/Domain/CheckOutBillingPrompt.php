<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class CheckOutBillingPrompt
{
    /**
     * @param list<CheckOutBillingOption> $options
     */
    public function __construct(
        public bool $shouldPrompt,
        public string $plannedShiftSummary,
        public string $plannedStartFormatted,
        public string $plannedEndFormatted,
        public string $physicalStartFormatted,
        public string $physicalEndFormatted,
        public bool $startDeviated,
        public bool $endDeviated,
        public int $endDeviationMinutes,
        public bool $canUseSpontaneousOvertimeWithoutBreak,
        public array $options,
    ) {
    }
}
