<?php

declare(strict_types=1);

namespace App\Contracts\AbsenceRequests;

final readonly class FacilityAbsenceRequestsRollup
{
    public function __construct(
        public int $pendingAbsenceRequestsCount = 0,
        public int $pendingTimeCorrectionRequestsCount = 0,
        public int $pendingRemoteWorkRequestsCount = 0,
        public int $openKarenzSickLeavesCount = 0,
    ) {
    }
}
