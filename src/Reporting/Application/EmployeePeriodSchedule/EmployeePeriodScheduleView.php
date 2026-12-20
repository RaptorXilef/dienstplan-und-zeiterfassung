<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeePeriodSchedule;

final readonly class EmployeePeriodScheduleView
{
    /**
     * @param list<EmployeePeriodWeekGroupView>            $weekGroups
     * @param list<array{id: string, displayName: string}> $selectableStaff
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public int $planningYear,
        public string $fromIso,
        public string $toIso,
        public string $periodRangeLabel,
        public ?string $activePreset,
        public bool $canViewHoursColumns,
        public int $totalBreakMinutes,
        public int $totalNetMinutes,
        public string $totalNetFormatted,
        public array $weekGroups,
        public array $selectableStaff,
    ) {
    }
}
