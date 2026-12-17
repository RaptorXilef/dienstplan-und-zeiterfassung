<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\OvertimeCredits;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class GrantOvertimeCreditCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public StaffId $staffId,
        public string $creditDateIso,
        public int $hours,
        public int $minutes,
        public ?string $reasonPreset,
        public ?string $reasonNote,
        public AuthenticatedActorInterface $actor,
    ) {
    }
}
