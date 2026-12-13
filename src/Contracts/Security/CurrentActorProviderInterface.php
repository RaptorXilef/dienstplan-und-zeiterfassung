<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface CurrentActorProviderInterface
{
    public function getCurrentActor(): ?AuthenticatedActorInterface;

    public function requireCurrentActor(): AuthenticatedActorInterface;
}
