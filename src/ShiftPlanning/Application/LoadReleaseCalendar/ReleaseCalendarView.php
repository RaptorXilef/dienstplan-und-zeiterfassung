<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\LoadReleaseCalendar;

use App\Contracts\Facility\FacilityStorageMode;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

final readonly class ReleaseCalendarView
{
    /**
     * @param list<int>                       $availableYears
     * @param list<ReleaseCalendarMonthGroup> $months
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
        public int $year,
        public int $weeksInYear,
        public array $availableYears,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public SchedulePublishEmailScope $schedulePublishEmailScope,
        public array $months,
        public int $totalWeeks,
        public int $publishedCount,
        public int $draftCount,
        public int $modifiedCount,
        public int $emptyCount,
        public int $openCount,
    ) {
    }
}
