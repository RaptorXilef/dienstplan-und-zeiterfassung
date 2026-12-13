<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RecordSickLeave;

use App\AbsenceRequests\Domain\SickLeaveType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class RecordSickLeaveRangeCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public SickLeaveType $sickLeaveType,
        public string $startDateIso,
        public string $endDateIso,
        public ?string $note,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
