<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\StaffId;

final readonly class TrackedDaySummary
{
    /**
     * @param list<ShiftBlockRecord> $allBlocks
     * @param list<string>           $blockWorkLocations
     * @param list<ShiftBlockRecord> $breakBlocks
     */
    public function __construct(
        public string $date,
        public StaffId $staffId,
        public int $checkInHour,
        public int $checkInMinute,
        public int $checkOutHour,
        public int $checkOutMinute,
        public int $recordedBreakMinutes,
        public int $effectiveBreakMinutes,
        public int $netMinutes,
        public bool $wasRetroactivelyEdited,
        public string $confirmationStatus,
        public ?int $secondBlockStartHour = null,
        public ?int $secondBlockStartMinute = null,
        public ?int $secondBlockEndHour = null,
        public ?int $secondBlockEndMinute = null,
        public ?string $physicalPresenceLabel = null,
        public ?string $spontaneousOvertimeReason = null,
        public bool $statutoryBreakWarningTriggered = false,
        public int $appliedBreakGraceMinutes = 0,
        public array $allBlocks = [],
        public bool $hasRemoteWork = false,
        public int $remoteWorkMinutes = 0,
        public array $blockWorkLocations = [],
        public array $breakBlocks = [],
        public bool $continuesNextDay = false,
        public bool $continuesFromPreviousDay = false,
        public ?string $overnightSourceDateIso = null,
        public ?string $overnightTargetDateIso = null,
        public ?int $grossMinutes = null,
    ) {
    }

    public function resolvedGrossMinutes(): int
    {
        return $this->grossMinutes ?? ($this->netMinutes + $this->effectiveBreakMinutes);
    }

    /**
     * @return list<ShiftBlockRecord>
     */
    public function allEffectiveBlocks(): array
    {
        if ($this->allBlocks !== []) {
            return $this->allBlocks;
        }

        $blocks = [
            new ShiftBlockRecord(
                startHour: $this->checkInHour,
                startMinute: $this->checkInMinute,
                endHour: $this->checkOutHour,
                endMinute: $this->checkOutMinute,
            ),
        ];

        if (
            $this->secondBlockStartHour !== null
            && $this->secondBlockStartMinute !== null
            && $this->secondBlockEndHour !== null
            && $this->secondBlockEndMinute !== null
        ) {
            $blocks[] = new ShiftBlockRecord(
                startHour: $this->secondBlockStartHour,
                startMinute: $this->secondBlockStartMinute,
                endHour: $this->secondBlockEndHour,
                endMinute: $this->secondBlockEndMinute,
            );
        }

        return $blocks;
    }

    /**
     * @return list<ShiftBlockRecord>
     */
    public function additionalBlocks(): array
    {
        $blocks = $this->allEffectiveBlocks();

        return count($blocks) > 2 ? array_slice($blocks, 2) : [];
    }
}
