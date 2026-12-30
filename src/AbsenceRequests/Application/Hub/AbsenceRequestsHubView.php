<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\AnnualCalendarProjection;
use App\AbsenceRequests\Domain\CapacityCalendarDay;

/**
 * @phpstan-type CapacityCalendarCell array{
 *     dayOfMonth: int,
 *     isoDate: string,
 *     dateGerman: string,
 *     isWeekend: bool,
 *     isToday: bool,
 *     day: ?CapacityCalendarDay,
 * }
 * @phpstan-type CapacityCalendarMonth array{
 *     monthNumber: int,
 *     monthName: string,
 *     leadingEmptyDays: int,
 *     days: list<CapacityCalendarCell>,
 * }
 */
final readonly class AbsenceRequestsHubView
{
    /**
     * @param list<CapacityCalendarDay>                                                                              $capacityCalendar
     * @param list<AbsenceRequestItemView>                                                                           $ownAbsenceRequests
     * @param list<TimeCorrectionItemView>                                                                           $ownTimeCorrectionRequests
     * @param list<AbsenceRequestItemView>                                                                           $pendingAbsenceRequests
     * @param list<AbsenceRequestItemView>                                                                           $decidedAbsenceRequests
     * @param list<TimeCorrectionItemView>                                                                           $pendingTimeCorrectionRequests
     * @param list<TimeCorrectionItemView>                                                                           $decidedTimeCorrectionRequests
     * @param list<QuotaRuleItemView>                                                                                $quotaRules
     * @param list<array{id: string, displayName: string, areaName: ?string, hasLinkedAccount: bool}>                $staffOptions
     * @param list<SickLeaveItemView>                                                                                $recentSickLeaves
     * @param list<RemoteWorkRequestItemView>                                                                        $ownRemoteWorkRequests
     * @param list<RemoteWorkRequestItemView>                                                                        $pendingRemoteWorkRequests
     * @param list<RemoteWorkRequestItemView>                                                                        $decidedRemoteWorkRequests
     * @param list<int>                                                                                              $availableCapacityYears
     * @param list<CapacityCalendarMonth>                                                                            $capacityMonths
     * @param list<SickLeaveItemView>                                                                                $ownSickLeaves
     * @param list<AbsenceRequestItemView>                                                                           $pendingCancellationRequests
     * @param list<SickLeaveItemView>                                                                                $activeKarenzSickLeaves
     * @param list<array{code: string, fullName: string, cssSlug: string, isSensitive: bool, effectSummary: string}> $requestableCustomCodes
     * @param list<AbsenceRequestItemView>                                                                           $ownPendingConfirmationAbsences
     * @param list<AbsenceRequestItemView>                                                                           $disputedDirectAbsences
     * @param list<array{id: string, name: string}>                                                                  $annualCalendarAreas
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public int $planningYear,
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
        public bool $ownRemoteWorkAllowed = false,
        public bool $hasPendingOwnRemoteWorkRequest = false,
        public array $ownRemoteWorkRequests = [],
        public array $pendingRemoteWorkRequests = [],
        public array $decidedRemoteWorkRequests = [],
        public int $selectedCapacityYear = 2026,
        public array $availableCapacityYears = [],
        public array $capacityMonths = [],
        public array $ownSickLeaves = [],
        public array $pendingCancellationRequests = [],
        public array $activeKarenzSickLeaves = [],
        public int $effectiveMaxKarenzDaysPerYear = 3,
        public bool $azvEnabled = true,
        public bool $rtEnabled = true,
        public bool $buEnabled = true,
        public bool $showAzvTile = true,
        public bool $showRtTile = true,
        public array $requestableCustomCodes = [],
        public bool $canApproveLeadRequests = false,
        public bool $canAccessAnnualCalendar = false,
        public array $ownPendingConfirmationAbsences = [],
        public array $disputedDirectAbsences = [],
        public ?AnnualCalendarProjection $annualCalendar = null,
        public array $annualCalendarAreas = [],
        public ?string $selectedCalendarAreaId = null,
    ) {
    }
}
