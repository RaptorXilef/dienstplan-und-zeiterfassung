<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Domain\AutoSchedule\AutoScheduleDraftResult;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\StaffMemberRecord;

final readonly class AutoSchedulePageView
{
    /**
     * @param list<StaffMemberRecord> $activeStaff
     * @param array<string, string>   $areaNamesById
     */
    public function __construct(
        public FacilitySummary $facility,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public int $weeksInYear,
        public int $defaultFromWeek,
        public int $defaultToWeek,
        public AutomationConfigRecord $config,
        public array $activeStaff,
        public array $areaNamesById,
        public ?string $activeDraftId,
        public ?AutoScheduleDraftResult $draft,
        public bool $isAreaScopedPlaner,
    ) {
    }
}
