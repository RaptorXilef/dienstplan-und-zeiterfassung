<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Contracts\Automation\AutoScheduleFillPortInterface;
use App\Contracts\Automation\AutoScheduleFillResult;
use App\Contracts\Workspace\WorkspaceSnapshot;

final readonly class AutoScheduleFillAdapter implements AutoScheduleFillPortInterface
{
    public function __construct(
        private AutoScheduleSolver $solver = new AutoScheduleSolver(),
    ) {
    }

    public function fillRemainingForWeek(
        WorkspaceSnapshot $snapshot,
        int $weekNumber,
        array $allowedAreaIds = [],
        bool $includeWeekend = false,
    ): AutoScheduleFillResult {
        $draftResult = $this->solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: $weekNumber,
            toWeek: $weekNumber,
            conflictMode: ApplyConflictMode::PreserveAbsencesAndExisting,
            allowedAreaIds: $allowedAreaIds,
            includeWeekend: $includeWeekend,
        ));

        $draftWeek = $draftResult->weeks[0];
        $diagnosticMessages = array_values(array_unique(array_merge(
            $draftResult->diagnostics->fairnessWarnings,
            $draftResult->diagnostics->coverageExplanations,
        )));

        return new AutoScheduleFillResult(
            filledWeek: $draftWeek->schedule,
            coverageReport: $draftWeek->coverageReport,
            assignedShiftsCount: $draftWeek->assignedShifts,
            preservedManualShiftsCount: $draftWeek->preservedExistingShifts,
            preservedAbsencesCount: $draftWeek->preservedAbsences,
            diagnosticMessages: $diagnosticMessages,
        );
    }
}
