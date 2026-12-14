<?php

declare(strict_types=1);

namespace App\Reporting\Application\AreaSchedule;

final readonly class AreaGroupView
{
    /**
     * @param list<AreaScheduleStaffEntryView> $staffEntries
     * @param array<int, AreaDayCoverageView>  $dailyCoverage
     * @param list<AreaScheduleStaffEntryView> $incomingSupportEntries
     */
    public function __construct(
        public ?string $areaId,
        public string $areaName,
        public array $staffEntries,
        public array $dailyCoverage,
        public array $incomingSupportEntries = [],
    ) {
    }
}
