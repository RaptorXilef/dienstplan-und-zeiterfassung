<?php

declare(strict_types=1);

namespace App\Identity\Application\SecuritySettings;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Identity\Domain\Security\TotpConfig;

final readonly class UpdateSystemSecuritySettingsCommand
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public TotpConfig $defaultTotpConfig,
        public bool $allowUserTotpOverride,
    ) {
    }
}
