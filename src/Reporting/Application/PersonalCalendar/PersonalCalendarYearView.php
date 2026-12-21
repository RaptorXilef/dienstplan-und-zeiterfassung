<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

final readonly class PersonalCalendarYearView
{
    /**
     * @param list<int>                                    $availableYears
     * @param list<array{id: string, displayName: string}> $selectableStaff
     * @param list<CalendarMonthBlock>                     $months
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
        public array $availableYears,
        public int $previousYear,
        public int $nextYear,
        public string $todayIso,
        public int $todayYear,
        public int $todayMonth,
        public int $todayIsoYear,
        public int $todayIsoWeek,
        public bool $isOwnCalendar,
        public bool $canSwitchStaff,
        public array $selectableStaff,
        public bool $canViewTimesheet,
        public bool $canAccessAbsenceRequests,
        public bool $timeTrackingEnabled,
        public bool $publishedOnly,
        public int $workedDays,
        public int $remoteWorkDays,
        public float $vacationUsedDays,
        public float $vacationRemainingDays,
        public float $azvRemainingDays,
        public float $regenerationRemainingDays,
        public int $sickDays,
        public int $overtimeReductionDays,
        public int $eventDays,
        public string $overtimeBalanceFormatted,
        public int $overtimeBalanceMinutes,
        public string $totalTargetFormatted,
        public string $totalNetFormatted,
        public array $months,
    ) {
    }
}
