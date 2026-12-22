<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\OpenPastTimeRecordSummary;

final readonly class DashboardEmployeeSectionView
{
    /**
     * @param list<DashboardDayShiftView>     $upcomingShifts
     * @param list<OpenPastTimeRecordSummary> $openPastPunches
     */
    public function __construct(
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public ?DashboardDayShiftView $todayShift,
        public array $upcomingShifts,
        public ?DashboardPunchStatus $todayPunchStatus,
        public int $pendingEditConfirmationsCount,
        public int $disputedEditsCount,
        public int $incomingSwapsAwaitingConsentCount,
        public int $openOwnSwapProposalsCount,
        public int $pendingAbsenceRequestsCount,
        public int $pendingTimeCorrectionRequestsCount,
        public bool $canClockOwn,
        public bool $canSubmitRequests,
        public bool $canSubmitDayEvents,
        public bool $canViewOwnTimesheet,
        public array $openPastPunches = [],
    ) {
    }

    public function hasPersonalActionCallouts(): bool
    {
        return $this->openPastPunches !== []
            || $this->pendingEditConfirmationsCount > 0
            || $this->disputedEditsCount > 0
            || $this->incomingSwapsAwaitingConsentCount > 0
            || $this->pendingAbsenceRequestsCount > 0
            || $this->pendingTimeCorrectionRequestsCount > 0;
    }
}
