<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

use App\SharedKernel\Domain\Timeline\DayWorkTimelineView;

final readonly class CalendarDayCellView
{
    /**
     * @param list<string>                     $plannedBlockLabels
     * @param list<CalendarTrackedSegmentView> $actualSegments
     * @param list<CalendarDayEventView>       $events
     */
    public function __construct(
        public string $isoDate,
        public int $dayOfMonth,
        public int $dayOfWeek,
        public string $weekdayShort,
        public string $weekdayLong,
        public string $dateGerman,
        public int $isoYear,
        public int $isoWeek,
        public bool $isToday,
        public bool $isPast,
        public bool $isWeekend,
        public CalendarDayStatus $status,
        public string $statusCssClass,
        public string $statusLabel,
        public bool $showCompactStatusPill,
        public bool $hasRemoteWork,
        public ?string $plannedSummary,
        public ?string $actualSummary,
        public array $plannedBlockLabels,
        public array $actualSegments,
        public int $breakMinutes,
        public string $targetFormatted,
        public string $netFormatted,
        public string $deltaFormatted,
        public int $deltaMinutes,
        public ?string $scheduleNote,
        public ?string $facilityNotice,
        public ?string $employeeTimesheetNote,
        public bool $wasRetroactivelyEdited,
        public ?string $physicalPresenceLabel,
        public ?string $spontaneousOvertimeReason,
        public bool $hasEvents,
        public array $events,
        public string $tooltipSummary,
        public ?DayWorkTimelineView $timeline = null,
        public bool $continuesNextDay = false,
        public bool $continuesFromPreviousDay = false,
    ) {
    }
}
