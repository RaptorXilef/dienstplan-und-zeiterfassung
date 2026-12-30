<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Dashboard;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\TimeTracking\EmployeeUpcomingScheduleSummary;
use App\Contracts\TimeTracking\OpenPastTimeRecordSummary;
use App\SharedKernel\Domain\Timeline\DayWorkTimelineView;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Application\OvertimeCredits\OvertimeCreditItemView;
use App\TimeTracking\Application\View\TimeRecordView;
use App\TimeTracking\Domain\CheckInBillingPrompt;
use App\TimeTracking\Domain\CheckOutBillingPrompt;
use App\TimeTracking\Domain\LiveDayWorkSummary;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeTrackingReasonPresets;
use App\TimeTracking\Domain\WeeklyClockProgressView;

final readonly class EmployeeClockDashboardView
{
    /**
     * @param list<TimeRecordView>            $pendingConfirmations
     * @param list<TimeRecordView>            $recentRecords
     * @param list<string>                    $earlyCheckInReasonPresets
     * @param list<string>                    $lateCheckOutReasonPresets
     * @param list<string>                    $sameDayAdjustmentReasonPresets
     * @param list<OvertimeCreditItemView>    $ownOvertimeCredits
     * @param list<OpenPastTimeRecordSummary> $openPastPunches
     * @param list<string>                    $checkoutableOpenPastRecordIds
     * @param list<string>                    $overlapBlockedOpenPastRecordIds
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public bool $timeTrackingEnabled,
        public OvertimeCalculationSource $overtimeCalculationSource,
        public bool $canClockOwn,
        public bool $canViewOverview,
        public bool $hasLinkedStaff,
        public ?string $linkedStaffId,
        public ?string $linkedStaffDisplayName,
        public string $todayIso,
        public string $todayLabel,
        public string $currentServerTimeIso,
        public PunchSessionStatus $todayStatus,
        public ?TimeRecordView $todayRecord,
        public bool $canCheckIn,
        public bool $canStartBreak,
        public bool $canEndBreak,
        public bool $canCheckOut,
        public array $pendingConfirmations,
        public array $recentRecords,
        public ?string $plannedShiftSummary = null,
        public ?CheckInBillingPrompt $checkInPrompt = null,
        public ?CheckOutBillingPrompt $checkOutPrompt = null,
        public int $breakGracePeriodMinutes = 10,
        public ?string $todayStatutoryBreakWarningMessage = null,
        public ?LiveDayWorkSummary $liveDaySummary = null,
        public bool $isMinor = false,
        public BreakCalculationSetting $breakCalculationSetting = BreakCalculationSetting::MinuteExact,
        public bool $canAdjustSameDayBilling = false,
        public ?SameDayBillingAdjustmentBoundsView $sameDayBillingBounds = null,
        public array $earlyCheckInReasonPresets = TimeTrackingReasonPresets::EARLY_CHECK_IN,
        public array $lateCheckOutReasonPresets = TimeTrackingReasonPresets::LATE_CHECK_OUT,
        public array $sameDayAdjustmentReasonPresets = TimeTrackingReasonPresets::SAME_DAY_ADJUSTMENT,
        public ?EmployeeUpcomingScheduleSummary $upcomingScheduleSummary = null,
        public array $ownOvertimeCredits = [],
        public int $ownOvertimeCreditTotalMinutes = 0,
        public string $ownOvertimeCreditTotalFormatted = '+00:00',
        public ?string $ownOvertimeCreditPeriodLabel = null,
        public bool $remoteWorkAllowed = false,
        public WorkLocation $defaultWorkLocation = WorkLocation::OnSite,
        public bool $kioskAllowRemoteToggle = false,
        public bool $hasPendingRemoteWorkRequest = false,
        public ?DayWorkTimelineView $dayTimeline = null,
        public ?DayWorkTimelineView $compactDayTimeline = null,
        public array $openPastPunches = [],
        public bool $isActiveOvernightShift = false,
        public ?string $activeOvernightBadgeLabel = null,
        public ?string $restPeriodWarningMessage = null,
        public array $checkoutableOpenPastRecordIds = [],
        public array $overlapBlockedOpenPastRecordIds = [],
        public ?WeeklyClockProgressView $weeklyProgress = null,
    ) {
    }
}
