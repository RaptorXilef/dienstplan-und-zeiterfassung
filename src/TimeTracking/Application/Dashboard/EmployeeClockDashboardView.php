<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Dashboard;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\TimeTracking\Application\View\TimeRecordView;
use App\TimeTracking\Domain\CheckInBillingPrompt;
use App\TimeTracking\Domain\CheckOutBillingPrompt;
use App\TimeTracking\Domain\LiveDayWorkSummary;
use App\TimeTracking\Domain\PunchSessionStatus;

final readonly class EmployeeClockDashboardView
{
    /**
     * @param list<TimeRecordView> $pendingConfirmations
     * @param list<TimeRecordView> $recentRecords
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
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
    ) {
    }
}
