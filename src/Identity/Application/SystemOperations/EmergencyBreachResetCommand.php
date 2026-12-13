<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Contracts\Security\AuthenticatedActorInterface;

final readonly class EmergencyBreachResetCommand
{
    public function __construct(
        public ?AuthenticatedActorInterface $actor = null,
        public bool $onlyAdmins = false,
        public bool $includePasskeys = false,
        public string $source = 'browser',
    ) {
    }
}
