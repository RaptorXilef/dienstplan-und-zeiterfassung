<?php

declare(strict_types=1);

namespace App\Contracts\ShiftPlanning;

final readonly class ShiftChangeDashboardSummary
{
    public function __construct(
        public int $employeeIncomingSwapsAwaitingConsentCount = 0,
        public int $employeeOpenOwnProposalsCount = 0,
        public int $managementPendingProposalsCount = 0,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
