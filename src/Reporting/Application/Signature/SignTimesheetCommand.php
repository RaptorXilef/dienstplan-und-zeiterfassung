<?php

declare(strict_types=1);

namespace App\Reporting\Application\Signature;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class SignTimesheetCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public int $year,
        public int $month,
        public AuthenticatedActorInterface $actor,
        public bool $confirmAccuracy,
        public TimesheetSignatureMode $signatureMode,
        public ?string $typedName = null,
        public ?string $signatureImageDataUri = null,
        public bool $isKioskSession = false,
    ) {
    }
}
