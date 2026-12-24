<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Notifications\FictionalEmailAccountLookupInterface;
use App\Identity\Application\Port\UserRepositoryInterface;

final readonly class DoctrineFictionalEmailAccountLookup implements FictionalEmailAccountLookupInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {
    }

    public function isEmailMarkedFictional(string $email): bool
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return false;
        }

        return $this->userRepository->findByEmail($normalized)?->isFictionalEmail() ?? false;
    }
}
