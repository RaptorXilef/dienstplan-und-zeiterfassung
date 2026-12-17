<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Handles global system and carrier permissions without a facility subject.
 *
 * @extends Voter<string, null>
 */
final class SystemPermissionVoter extends Voter
{
    private const array SUPPORTED_ATTRIBUTES = [
        Permission::CarrierManage->value,
        Permission::SystemManageSuperAdmins->value,
        Permission::SystemManagePermissionGroups->value,
        Permission::SystemViewAuditLog->value,
    ];

    public function __construct(
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function supportsAttribute(string $attribute): bool
    {
        return in_array($attribute, self::SUPPORTED_ATTRIBUTES, true);
    }

    public function supportsType(string $subjectType): bool
    {
        return $subjectType === 'null';
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute) && $subject === null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $actor = $token->getUser();
        if (!$actor instanceof AuthenticatedActorInterface || !$actor->isActive()) {
            return false;
        }

        if ($actor instanceof UserEntity) {
            $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if (!$actor->isEffectivelyActive($now)) {
                return false;
            }
        }

        $permission = Permission::tryFrom($attribute);
        if ($permission === null) {
            return false;
        }

        return $actor->hasEffectivePermission($permission);
    }
}
