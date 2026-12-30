<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\EmployeeResponse;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class RespondToAbsenceEntryCommand
{
    public const string DECISION_CONFIRM = 'confirm';
    public const string DECISION_DISPUTE = 'dispute';

    public function __construct(
        public FacilityId $facilityId,
        public string $requestId,
        public string $decision,
        public ?string $note,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
