<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class ActiveUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof UserEntity && !$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('Dieses Benutzerkonto ist deaktiviert.');
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        if ($user instanceof UserEntity && !$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('Dieses Benutzerkonto ist deaktiviert.');
        }
    }
}
