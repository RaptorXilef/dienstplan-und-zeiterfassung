<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\SelfDayEvents;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\ShiftPlanning\Application\View\DayEventView;

final readonly class EmployeeDayEventsView
{
    /**
     * @param list<array{
     *     dayOfWeek: int,
     *     shortLabel: string,
     *     dateLabel: string,
     *     dateIso: string,
     *     shiftSummary: ?string,
     *     dayNote: ?string,
     *     events: list<DayEventView>,
     * }> $days
     * @param list<DayEventTemplateRecord>          $selfEntryTemplates
     * @param list<array{id: string, name: string}> $targetAreas
     */
    public function __construct(
        public FacilitySummary $facility,
        public int $year,
        public int $weekNumber,
        public int $weeksInYear,
        public int $previousYear,
        public int $previousWeek,
        public int $nextYear,
        public int $nextWeek,
        public string $weekRangeLabel,
        public bool $databaseModeRequired,
        public bool $workspaceLoaded,
        public ?string $staffDisplayName,
        public ?string $primaryAreaId,
        public ?string $primaryAreaName,
        public array $days,
        public array $selfEntryTemplates,
        public array $targetAreas,
        public bool $showWeekend = false,
        public bool $hasWeekendEntries = false,
    ) {
    }
}
