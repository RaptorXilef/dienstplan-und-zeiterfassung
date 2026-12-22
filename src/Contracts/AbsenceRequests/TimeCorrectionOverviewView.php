<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

final readonly class TimeCorrectionOverviewView
{
    /**
     * @param list<TimeCorrectionSummaryDto> $ownRequests
     * @param list<TimeCorrectionSummaryDto> $pendingForManagement
     */
    public function __construct(
        public bool $timeTrackingEnabled,
        public bool $canSubmitOwn,
        public bool $canDecideAny,
        public array $ownRequests,
        public array $pendingForManagement,
    ) {
    }

    public static function empty(): self
    {
        return new self(
            timeTrackingEnabled: false,
            canSubmitOwn: false,
            canDecideAny: false,
            ownRequests: [],
            pendingForManagement: [],
        );
    }
}
