<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutoSchedule\AutoScheduleDiagnostics;
use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\FacilityId;

final readonly class StoredAutoScheduleDraft
{
    /**
     * @param list<WeekScheduleRecord>                                                                     $weeks
     * @param array<int, list<string>>                                                                     $weekNotesByNumber
     * @param array<int, array{assignedShifts: int, preservedAbsences: int, preservedExistingShifts: int}> $weekStatsByNumber
     */
    public function __construct(
        public string $draftId,
        public FacilityId $facilityId,
        public int $planningYear,
        public int $fromWeek,
        public int $toWeek,
        public ApplyConflictMode $conflictMode,
        public array $weeks,
        public array $weekNotesByNumber,
        public array $weekStatsByNumber,
        public AutoScheduleDiagnostics $diagnostics,
        public string $createdAtIso,
        public int $variationSeed = 0,
        public bool $includeWeekend = false,
        public AutoPlanningMode $planningMode = AutoPlanningMode::Rules,
    ) {
    }
}
