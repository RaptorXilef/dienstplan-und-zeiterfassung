<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\EmployeeResponse;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class RespondToTimeRecordEditCommand
{
    public const string DECISION_CONFIRM = 'confirm';
    public const string DECISION_DISPUTE = 'dispute';

    public function __construct(
        public FacilityId $facilityId,
        public string $recordId,
        public string $decision,
        public ?string $note,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
