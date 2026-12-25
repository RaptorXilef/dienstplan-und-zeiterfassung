<?php

declare(strict_types=1);

namespace App\Identity\Application\AccountSelfService;

use App\Identity\Infrastructure\Persistence\Entity\UserEntity;

final readonly class ChangeOwnEmailCommand
{
    /**
     * @param \Closure(string): string $confirmUrlBuilder
     */
    public function __construct(
        public UserEntity $user,
        public string $currentPassword,
        public string $newEmail,
        public \Closure $confirmUrlBuilder,
    ) {
    }
}
