<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\OvertimeCredits;

use App\Contracts\Facility\FacilityStorageMode;
use App\TimeTracking\Domain\OvertimeCreditReasonPresets;

final readonly class OvertimeCreditManagementView
{
    /**
     * @param list<array{id: string, displayName: string, areaName: ?string, isActive: bool}> $staffOptions
     * @param list<array{endYear: int, periodKey: string, displayLabel: string}>              $availablePeriods
     * @param list<OvertimeCreditItemView>                                                    $credits
     * @param list<string>                                                                    $reasonPresets
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public int $selectedEndYear,
        public string $periodKey,
        public string $periodDisplayLabel,
        public string $periodStartIso,
        public string $periodEndIso,
        public string $cutoffDateLabel,
        public ?string $selectedStaffId,
        public string $defaultCreditDateIso,
        public array $staffOptions,
        public array $availablePeriods,
        public array $credits,
        public int $activeCount,
        public int $revokedCount,
        public int $activeTotalMinutes,
        public string $activeTotalFormatted,
        public float $activeTotalDecimal,
        public bool $timeTrackingEnabled = false,
        public array $reasonPresets = OvertimeCreditReasonPresets::ALL,
    ) {
    }
}
