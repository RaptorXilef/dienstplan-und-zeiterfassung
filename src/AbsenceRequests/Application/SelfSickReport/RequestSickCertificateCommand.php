<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\SelfSickReport;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class RequestSickCertificateCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public string $sickRecordId,
        public ?string $note,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
