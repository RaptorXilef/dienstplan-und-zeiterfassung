<?php

declare(strict_types=1);

namespace App\Identity\Application\ToggleUserActive;

use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;

final readonly class ToggleUserActiveHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {
    }

    public function handle(ToggleUserActiveCommand $command): UserEntity
    {
        if (!$command->active && $command->targetUserId->equals($command->actingUserId)) {
            throw new \InvalidArgumentException('Das eigene Benutzerkonto kann nicht deaktiviert werden.');
        }

        $user = $this->userRepository->findById($command->targetUserId);
        if ($user === null) {
            throw new \InvalidArgumentException(sprintf('User "%s" was not found.', $command->targetUserId->toString()));
        }

        if ($command->active) {
            $user->activate();
        } else {
            $user->deactivate();
        }

        $this->userRepository->save($user);

        return $user;
    }
}
