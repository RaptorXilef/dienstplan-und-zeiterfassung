<?php

declare(strict_types=1);

namespace App\Reporting\Application\WeeklySchedulePdf;

use App\ShiftPlanning\Domain\WeekPublicationStatus;

final readonly class WeeklySchedulePdfView
{
    /**
     * @param list<array{dayOfWeek: int, shortLabel: string, dateLabel: string, isoDate: string, isWeekend: bool}> $weekdays
     * @param array<int, string>                                                                                   $facilityDayNotices
     * @param list<WeeklySchedulePdfAreaGroupView>                                                                 $areaGroups
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public bool $workspaceLoaded,
        public int $year,
        public int $weekNumber,
        public string $weekRangeLabel,
        public string $mode,
        public string $source,
        public string $activeAreaName,
        public int $detailLevel,
        public bool $hasSensitiveAccess,
        public bool $showWeekend,
        public WeekPublicationStatus $publicationStatus,
        public ?string $publishedAtFormatted,
        public array $weekdays,
        public array $facilityDayNotices,
        public array $areaGroups,
        public bool $showAzvInSchedule = true,
        public bool $showRtInSchedule = true,
        public bool $showBuInSchedule = true,
        public bool $personalOnly = false,
        public ?string $personalStaffDisplayName = null,
    ) {
    }

    public function isSimpleMode(): bool
    {
        return $this->mode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE;
    }

    public function hasAnyRows(): bool
    {
        foreach ($this->areaGroups as $group) {
            if ($group->rows !== []) {
                return true;
            }
        }

        return false;
    }
}
