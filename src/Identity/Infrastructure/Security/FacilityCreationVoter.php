<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, null>
 */
final class FacilityCreationVoter extends Voter
{
    public function supportsAttribute(string $attribute): bool
    {
        return $attribute === Permission::FacilityCreate->value;
    }

    public function supportsType(string $subjectType): bool
    {
        return $subjectType === 'null';
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === Permission::FacilityCreate->value && $subject === null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof AuthenticatedActorInterface || !$user->isActive()) {
            return false;
        }

        return $user->hasEffectivePermission(Permission::FacilityCreate);
    }
}
