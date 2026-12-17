<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

final readonly class PlannedShiftPreview
{
    public const string NO_SHIFT_LABEL = 'Kein Dienst geplant';

    /**
     * @param list<string> $timeBlocks Formatted time blocks, e.g. ["07:30 - 13:30", "14:00 - 16:00"]
     */
    public function __construct(
        public string $dateIso,
        public string $weekdayName,
        public string $formattedDate,
        public string $dateLabel,
        public array $timeBlocks,
        public int $plannedNetMinutes,
        public string $plannedNetFormatted,
        public ?string $statusOrNoteLabel,
        public ?string $areaName,
        public bool $hasWorkShift,
        public bool $isWeekend,
    ) {
    }

    public function timeBlocksSummary(): string
    {
        if ($this->timeBlocks === []) {
            return self::NO_SHIFT_LABEL;
        }

        return implode(' & ', $this->timeBlocks);
    }
}
