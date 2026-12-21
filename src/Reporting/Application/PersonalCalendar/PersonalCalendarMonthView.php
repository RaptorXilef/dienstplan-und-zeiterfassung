<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

final readonly class PersonalCalendarMonthView
{
    /**
     * @param list<int>                                    $availableYears
     * @param list<array{id: string, displayName: string}> $selectableStaff
     * @param list<CalendarWeekRowView>                    $weeks
     * @param list<CalendarDayCellView>                    $days
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public bool $workspaceLoaded,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public ?string $flextimeModeLabel,
        public int $year,
        public int $month,
        public string $monthName,
        public array $availableYears,
        public int $previousYear,
        public int $previousMonth,
        public int $nextYear,
        public int $nextMonth,
        public string $todayIso,
        public int $todayYear,
        public int $todayMonth,
        public int $jumpWeekIsoYear,
        public int $jumpWeekNumber,
        public bool $isOwnCalendar,
        public bool $canSwitchStaff,
        public array $selectableStaff,
        public bool $canViewTimesheet,
        public bool $canAccessAbsenceRequests,
        public bool $timeTrackingEnabled,
        public bool $publishedOnly,
        public string $totalTargetFormatted,
        public string $totalNetFormatted,
        public string $deltaFormatted,
        public int $deltaMinutes,
        public int $workedDays,
        public int $remoteWorkDays,
        public int $absenceDays,
        public int $eventDays,
        public array $weeks,
        public array $days,
    ) {
    }
}
