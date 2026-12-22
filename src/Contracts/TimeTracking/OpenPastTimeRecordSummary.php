<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\StaffId;

final readonly class OpenPastTimeRecordSummary
{
    /**
     * @param list<ShiftBlockRecord> $completedBlocks
     * @param list<string>           $completedBlockWorkLocations
     * @param list<ShiftBlockRecord> $breakBlocks
     */
    public function __construct(
        public string $recordId,
        public StaffId $staffId,
        public string $workDateIso,
        public string $workDateLabel,
        public DashboardPunchStatus $status,
        public string $firstCheckInFormatted,
        public string $openBlockStartFormatted,
        public array $completedBlocks = [],
        public array $completedBlockWorkLocations = [],
        public array $breakBlocks = [],
        public int $stampedBreakMinutes = 0,
    ) {
    }
}
