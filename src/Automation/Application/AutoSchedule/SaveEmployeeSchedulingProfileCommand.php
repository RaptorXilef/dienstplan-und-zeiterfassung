<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class SaveEmployeeSchedulingProfileCommand
{
    /**
     * @param list<int>                          $allowedWeekdays
     * @param list<EmployeeShiftAllowanceRecord> $shiftAllowances
     */
    public function __construct(
        public FacilityId $facilityId,
        public AuthenticatedActorInterface $actor,
        public StaffId $staffId,
        public bool $autoScheduleEnabled,
        public array $allowedWeekdays,
        public string $earliestStartTime,
        public string $latestEndTime,
        public ?string $preferredStartTime,
        public bool $allowSecondaryAreas,
        public array $shiftAllowances = [],
    ) {
    }
}
