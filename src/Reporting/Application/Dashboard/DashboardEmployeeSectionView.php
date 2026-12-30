<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\OpenPastTimeRecordSummary;

final readonly class DashboardEmployeeSectionView
{
    /**
     * @param list<DashboardDayShiftView>        $currentWeekShifts
     * @param list<OpenPastTimeRecordSummary>    $openPastPunches
     * @param list<DashboardEesReminderItemView> $eesReminders
     * @param list<DashboardOwnRequestItemView>  $openRequests
     * @param list<DashboardOwnRequestItemView>  $recentDecidedRequests
     * @param array<string, string|int>          $myScheduleRouteParams
     */
    public function __construct(
        public string $staffId,
        public string $staffDisplayName,
        public ?string $areaName,
        public ?DashboardDayShiftView $todayShift,
        public array $currentWeekShifts,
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
        public bool $isScheduledInRoster = true,
        public int $pendingRemoteWorkRequestsCount = 0,
        public array $eesReminders = [],
        public array $openRequests = [],
        public array $recentDecidedRequests = [],
        public string $myScheduleRouteName = 'app_schedule_index',
        public array $myScheduleRouteParams = [],
        public ?DashboardEmployeeLivePresenceView $livePresence = null,
        public int $pendingAbsenceConfirmationsCount = 0,
    ) {
    }

    public function totalOwnOpenRequestsCount(): int
    {
        return $this->pendingAbsenceRequestsCount
            + $this->pendingTimeCorrectionRequestsCount
            + $this->pendingRemoteWorkRequestsCount
            + $this->openOwnSwapProposalsCount;
    }

    public function hasPersonalActionCallouts(): bool
    {
        return $this->eesReminders !== []
            || $this->openPastPunches !== []
            || $this->pendingEditConfirmationsCount > 0
            || $this->pendingAbsenceConfirmationsCount > 0
            || $this->disputedEditsCount > 0
            || $this->incomingSwapsAwaitingConsentCount > 0
            || $this->pendingAbsenceRequestsCount > 0
            || $this->pendingTimeCorrectionRequestsCount > 0
            || $this->pendingRemoteWorkRequestsCount > 0;
    }
}
