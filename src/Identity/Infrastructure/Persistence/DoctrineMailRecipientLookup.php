<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Notifications\MailRecipientLookupInterface;
use App\Contracts\Notifications\MailRecipientProfile;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineMailRecipientLookup implements MailRecipientLookupInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {
    }

    public function findByUserId(UserId $userId): ?MailRecipientProfile
    {
        $user = $this->userRepository->findById($userId);
        if ($user === null) {
            return null;
        }

        return new MailRecipientProfile(
            userId: $user->getId(),
            email: $user->getEmail(),
            displayName: $user->getDisplayName(),
            facilityId: $user->getFacilityId(),
            carrierId: $user->carrierId(),
            isActive: $user->isActive(),
            preferences: $user->getMailPreferences(),
        );
    }
}
