<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class TeamPresenceStaffInput
{
    public function __construct(
        public string $staffId,
        public ?string $areaId,
        public bool $isSpecialist,
        public bool $isEmployedOnDate,
        public bool $hasScheduledShiftOnDate,
    ) {
    }
}
