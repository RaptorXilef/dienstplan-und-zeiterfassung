<?php

declare(strict_types=1);

namespace App\Reporting\Application\YearRollover;

final readonly class YearRolloverOptions
{
    public function __construct(
        public bool $includeInactiveStaff = false,
        public bool $carryOverLeave = true,
        public bool $carryOverOvertime = true,
        public bool $carryOverAzv = false,
        public bool $carryOverRegeneration = false,
        public bool $updateFacilityPlanningYear = false,
        public bool $confirmOverwrite = false,
    ) {
    }
}
