<?php

declare(strict_types=1);

namespace App\Contracts\ShiftPlanning;

final readonly class ShiftChangeDashboardSummary
{
    /**
     * @param list<DashboardShiftChangeItem> $employeeOpenItems
     * @param list<DashboardShiftChangeItem> $employeeRecentDecidedItems
     * @param array<string, string>          $employeeApprovedSwapLabelsByDateIso
     */
    public function __construct(
        public int $employeeIncomingSwapsAwaitingConsentCount = 0,
        public int $employeeOpenOwnProposalsCount = 0,
        public int $managementPendingProposalsCount = 0,
        public array $employeeOpenItems = [],
        public array $employeeRecentDecidedItems = [],
        public array $employeeApprovedSwapLabelsByDateIso = [],
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
