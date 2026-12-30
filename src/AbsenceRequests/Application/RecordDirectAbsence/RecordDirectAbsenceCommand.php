<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RecordDirectAbsence;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class RecordDirectAbsenceCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public AbsenceRequestType $type,
        public string $startDateIso,
        public string $endDateIso,
        public ?string $startTime,
        public ?string $endTime,
        public ?string $note,
        public bool $confirmQuotaOverride,
        public AuthenticatedActorInterface $actor,
        public ?string $customCode = null,
    ) {
    }
}
