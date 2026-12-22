<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\SubmitAbsenceRequest;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class SubmitAbsenceRequestCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public AbsenceRequestType $type,
        public string $startDateIso,
        public string $endDateIso,
        public ?string $startTime,
        public ?string $endTime,
        public ?string $employeeNote,
        public AuthenticatedActorInterface $actor,
        public ?string $customCode = null,
    ) {
    }
}
