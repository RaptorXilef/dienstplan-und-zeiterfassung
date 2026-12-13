<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class SecurityCurrentActorProvider implements CurrentActorProviderInterface
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function getCurrentActor(): ?AuthenticatedActorInterface
    {
        $user = $this->security->getUser();

        return $user instanceof AuthenticatedActorInterface ? $user : null;
    }

    public function requireCurrentActor(): AuthenticatedActorInterface
    {
        $actor = $this->getCurrentActor();
        if ($actor === null) {
            throw new AccessDeniedException('Authentication is required.');
        }

        return $actor;
    }
}
