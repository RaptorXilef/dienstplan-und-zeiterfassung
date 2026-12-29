<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\Workspace\ShiftBlockRecord;

final readonly class MidnightSplitDaySlice
{
    /**
     * @param list<ShiftBlockRecord> $workBlocks
     * @param list<string>           $blockWorkLocations
     * @param list<ShiftBlockRecord> $breakBlocks
     */
    public function __construct(
        public string $dateIso,
        public array $workBlocks,
        public array $blockWorkLocations,
        public array $breakBlocks,
        public int $recordedBreakMinutes,
        public int $effectiveBreakMinutes,
        public int $appliedBreakGraceMinutes,
        public int $netMinutes,
        public bool $hasRemoteWork,
        public int $remoteWorkMinutes,
        public bool $continuesNextDay,
        public bool $continuesFromPreviousDay,
        public ?string $overnightSourceDateIso,
        public ?string $overnightTargetDateIso,
        public ?int $grossMinutes = null,
    ) {
    }
}
