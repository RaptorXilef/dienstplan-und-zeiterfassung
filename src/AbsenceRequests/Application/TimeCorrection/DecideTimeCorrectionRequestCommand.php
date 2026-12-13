<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\TimeCorrection;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class DecideTimeCorrectionRequestCommand
{
    public const string DECISION_APPROVE = 'approve';
    public const string DECISION_REJECT = 'reject';

    public function __construct(
        public FacilityId $facilityId,
        public string $requestId,
        public string $decision,
        public ?string $decisionReason,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
