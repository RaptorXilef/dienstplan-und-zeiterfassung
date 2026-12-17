<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

use App\Contracts\Facility\BreakCalculationSetting;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

interface PlannedShiftLookupInterface
{
    public const int DEFAULT_LOOKAHEAD_DAYS = 21;

    public function findForEmployeeOnDate(
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
    ): ?PlannedShiftForDay;

    public function findUpcomingScheduleSummary(
        FacilityId $facilityId,
        StaffId $staffId,
        string $todayIso,
        bool $isYouth = false,
        BreakCalculationSetting $breakCalculationSetting = BreakCalculationSetting::MinuteExact,
        ?string $areaName = null,
        int $lookaheadDays = self::DEFAULT_LOOKAHEAD_DAYS,
    ): EmployeeUpcomingScheduleSummary;
}
