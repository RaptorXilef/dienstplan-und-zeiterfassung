<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\CapacityCalendarDay;
use App\Contracts\Facility\FacilityStorageMode;

final readonly class AbsenceRequestsHubView
{
    /**
     * @param list<CapacityCalendarDay>                                       $capacityCalendar
     * @param list<AbsenceRequestItemView>                                    $ownAbsenceRequests
     * @param list<TimeCorrectionItemView>                                    $ownTimeCorrectionRequests
     * @param list<AbsenceRequestItemView>                                    $pendingAbsenceRequests
     * @param list<AbsenceRequestItemView>                                    $decidedAbsenceRequests
     * @param list<TimeCorrectionItemView>                                    $pendingTimeCorrectionRequests
     * @param list<TimeCorrectionItemView>                                    $decidedTimeCorrectionRequests
     * @param list<QuotaRuleItemView>                                         $quotaRules
     * @param list<array{id: string, displayName: string, areaName: ?string}> $staffOptions
     * @param list<SickLeaveItemView>                                         $recentSickLeaves
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public int $planningYear,
        public FacilityStorageMode $storageMode,
        public bool $isDatabaseMode,
        public bool $timeTrackingEnabled,
        public bool $autoApproveHourlyOvertimeReduction,
        public bool $canSubmitOwn,
        public bool $canManageRequests,
        public bool $canDecideTimeCorrections,
        public bool $workspaceLoaded,
        public string $activeTab,
        public string $todayIso,
        public ?string $selectedCapacityMonth,
        public string $capacityRangeLabel,
        public ?OwnBalanceSummaryView $ownSummary,
        public array $capacityCalendar,
        public array $ownAbsenceRequests,
        public array $ownTimeCorrectionRequests,
        public array $pendingAbsenceRequests,
        public array $decidedAbsenceRequests,
        public array $pendingTimeCorrectionRequests,
        public array $decidedTimeCorrectionRequests,
        public array $quotaRules,
        public array $staffOptions,
        public array $recentSickLeaves,
    ) {
    }
}
