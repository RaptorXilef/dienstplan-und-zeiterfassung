<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Security\AuthenticatedActorInterface;

final readonly class CancelStaffSecondmentCommand
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public string $secondmentId,
        public ?string $shortenToDateIso = null,
    ) {
    }
}
