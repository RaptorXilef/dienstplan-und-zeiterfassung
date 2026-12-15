<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Identity\UserAvatarLookupInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineUserAvatarLookup implements UserAvatarLookupInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private AvatarStorageService $avatarStorage,
    ) {
    }

    public function hasAvatar(UserId $userId): bool
    {
        $user = $this->userRepository->findById($userId);
        if ($user === null || !$user->hasAvatar()) {
            return false;
        }

        return $this->avatarStorage->resolvePath($user->getAvatarFilename()) !== null;
    }
}
