<?php

declare(strict_types=1);

namespace App\Reporting\Application\WeeklySchedulePdf;

use App\ShiftPlanning\Domain\SimpleScheduleCell;

final readonly class WeeklySchedulePdfCellView
{
    /**
     * @param list<string> $plannedLines
     * @param list<string> $actualLines
     * @param list<string> $eventLabels
     */
    public function __construct(
        public int $dayOfWeek,
        public array $plannedLines,
        public array $actualLines = [],
        public ?string $displayNote = null,
        public ?string $absenceBadgeLabel = null,
        public array $eventLabels = [],
        public ?int $breakMinutes = null,
        public ?string $netFormatted = null,
        public bool $isInactiveDay = false,
        public ?string $inactiveLabel = null,
        public bool $isFlextimeDay = false,
        public ?SimpleScheduleCell $simpleCell = null,
    ) {
    }
}
