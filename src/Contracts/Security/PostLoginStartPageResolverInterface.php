<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\StartPagePreference;

interface PostLoginStartPageResolverInterface
{
    public function resolve(AuthenticatedActorInterface $actor): PostLoginStartPageTarget;

    public function resolveDefault(AuthenticatedActorInterface $actor): PostLoginStartPageTarget;

    /**
     * @return list<StartPagePreference>
     */
    public function availablePreferencesFor(AuthenticatedActorInterface $actor): array;

    public function isPreferenceAllowed(AuthenticatedActorInterface $actor, StartPagePreference $preference): bool;
}
