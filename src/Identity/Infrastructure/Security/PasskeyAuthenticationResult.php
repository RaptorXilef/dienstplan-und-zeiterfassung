<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;

final readonly class PasskeyAuthenticationResult
{
    public function __construct(
        public UserEntity $user,
        public UserPasskeyEntity $passkey,
        public bool $userVerified,
    ) {
    }
}
