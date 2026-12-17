<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\View;

final readonly class TimeRecordRevisionView
{
    public function __construct(
        public string $id,
        public string $editedByDisplayName,
        public string $editedAtFormatted,
        public string $reason,
        public string $previousSummary,
        public string $newSummary,
        public ?string $employeeDecision,
        public ?string $employeeDecisionLabel,
        public ?string $employeeDecisionNote,
        public ?string $employeeDecidedAtFormatted,
        public string $revisionType = 'retroactive_edit',
        public string $revisionTypeLabel = 'Leitungs-Korrektur',
        public bool $isEmployeeSameDayAdjustment = false,
    ) {
    }
}
