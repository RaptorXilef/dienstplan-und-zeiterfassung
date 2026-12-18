<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

use App\Contracts\Facility\FacilityStorageMode;

final readonly class AreaScheduleView
{
    /**
     * @param list<array{dayOfWeek: int, shortLabel: string, dateLabel: string, isoDate: string}> $weekdays
     * @param array<int, string>                                                                  $facilityDayNotices
     * @param list<array{id: string, name: string}>                                               $availableAreas
     * @param list<AreaGroupView>                                                                 $areaGroups
     * @param list<int>                                                                           $availableYears
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public int $year,
        public int $weekNumber,
        public int $weeksInYear,
        public string $weekRangeLabel,
        public int $previousYear,
        public int $previousWeek,
        public int $nextYear,
        public int $nextWeek,
        public array $weekdays,
        public array $facilityDayNotices,
        public array $availableAreas,
        public ?string $selectedAreaId,
        public bool $isPublicMaskedView,
        public array $areaGroups,
        public bool $useShortNames = false,
        public array $availableYears = [],
        public bool $hasWeekendEntries = false,
        public bool $showWeekend = false,
        public bool $isWeekPublishedForViewer = true,
    ) {
    }
}
