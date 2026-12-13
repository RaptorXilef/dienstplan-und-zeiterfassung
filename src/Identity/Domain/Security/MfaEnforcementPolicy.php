<?php

declare(strict_types=1);

namespace App\Identity\Domain\Security;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\UserManagementPolicy;
use App\SharedKernel\Domain\UserId;

final readonly class MfaEnforcementPolicy
{
    public function __construct(
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
    ) {
    }

    public function isMfaMandatory(UserRole $highestRole): bool
    {
        return $highestRole === UserRole::SuperAdmin || $highestRole === UserRole::Admin;
    }

    public function canDisableTotp(UserRole $highestRole, int $passkeyCount): bool
    {
        if (!$this->isMfaMandatory($highestRole)) {
            return true;
        }

        return $passkeyCount >= 1;
    }

    public function canDeletePasskey(UserRole $highestRole, bool $totpEnabled, int $remainingPasskeysAfterDelete): bool
    {
        if (!$this->isMfaMandatory($highestRole)) {
            return true;
        }

        return $totpEnabled || $remainingPasskeysAfterDelete >= 1;
    }

    public function canResetUserMfa(AuthenticatedActorInterface $actor, UserRole $targetRole): bool
    {
        if (!$actor->isActive()) {
            return false;
        }

        if ($targetRole === UserRole::SuperAdmin) {
            return $actor->isSuperAdmin() && $actor->hasEffectivePermission(Permission::SystemManageSuperAdmins);
        }

        if ($actor->isSuperAdmin()) {
            return true;
        }

        if ($actor->highestRole() === UserRole::Admin) {
            return $this->userManagementPolicy->canManageTargetRole($actor, $targetRole);
        }

        return false;
    }

    public function canResetTargetUserMfa(
        AuthenticatedActorInterface $actor,
        UserId $targetUserId,
        UserRole $targetRole,
    ): bool {
        if ($targetUserId->equals($actor->getActorUserId())) {
            return false;
        }

        return $this->canResetUserMfa($actor, $targetRole);
    }
}
