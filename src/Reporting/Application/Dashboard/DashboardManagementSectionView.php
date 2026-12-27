<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardManagementSectionView
{
    /**
     * @param list<DashboardExpiringCertificateView> $expiringCertificates
     */
    public function __construct(
        public ?DashboardQuickStartView $quickStart,
        public bool $canManageRequests,
        public int $pendingAbsenceRequestsCount,
        public int $pendingTimeCorrectionRequestsCount,
        public bool $canManageShiftChanges,
        public int $pendingShiftChangesCount,
        public bool $canViewTimeTrackingAlerts,
        public int $activeTimeTrackingAlertsCount,
        public int $pendingTimeEditConfirmationsTotal,
        public int $disputedTimeEditsTotal,
        public bool $canViewExpiringCertificates,
        public array $expiringCertificates,
        public ?DashboardTeamTodayView $teamToday,
        public int $openPastPunchesTotal = 0,
        public ?DashboardLivePresenceView $livePresence = null,
    ) {
    }

    public function totalPendingRequestApprovals(): int
    {
        return $this->pendingAbsenceRequestsCount + $this->pendingTimeCorrectionRequestsCount;
    }

    public function totalTimeTrackingAttentionCount(): int
    {
        return $this->activeTimeTrackingAlertsCount + $this->disputedTimeEditsTotal + $this->openPastPunchesTotal;
    }
}
