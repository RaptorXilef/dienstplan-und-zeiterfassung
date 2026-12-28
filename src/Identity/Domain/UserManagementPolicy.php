<?php

declare(strict_types=1);

namespace App\Identity\Domain;

use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\CarrierId;

final readonly class UserManagementPolicy
{
    public function __construct(
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
    ) {
    }

    /**
     * @return list<UserRole>
     */
    public function creatableRolesFor(AuthenticatedActorInterface $actor): array
    {
        if (!$actor->isActive()) {
            return [];
        }

        $roles = [];
        foreach (UserRole::cases() as $role) {
            if ($this->canManageTargetRole($actor, $role)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    public function canManageTargetRole(AuthenticatedActorInterface $actor, UserRole $targetRole): bool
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

        if ($targetRole->rank() >= $actor->highestRole()->rank()) {
            return false;
        }

        return match ($targetRole) {
            UserRole::Admin => false,
            UserRole::Carrier => $actor->isSystemAdmin() && $actor->hasEffectivePermission(Permission::CarrierManage),
            UserRole::RegionalLead => ($actor->isSystemAdmin() || $actor->highestRole() === UserRole::Carrier)
                && $actor->hasEffectivePermission(Permission::AccountManageLeitung),
            UserRole::Leitung => $actor->hasEffectivePermission(Permission::AccountManageLeitung),
            UserRole::Planer, UserRole::Mitarbeiter => $actor->hasEffectivePermission(Permission::AccountManageFacilityUsers),
        };
    }

    public function canChangeUserEmail(
        AuthenticatedActorInterface $actor,
        UserEntity $targetUser,
        ?FacilitySummary $targetFacility = null,
    ): bool {
        if (!$actor->isSystemAdmin() || $targetUser->isAnonymized()) {
            return false;
        }

        return $this->canManageUser($actor, $targetUser, $targetFacility);
    }

    public function canManageUser(
        AuthenticatedActorInterface $actor,
        UserEntity $targetUser,
        ?FacilitySummary $targetFacility = null,
    ): bool {
        if (!$this->canManageTargetRole($actor, $targetUser->highestRole())) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        if ($actor->highestRole() === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId === null) {
                return false;
            }

            if ($targetUser->highestRole() === UserRole::RegionalLead) {
                $targetCarrierId = $targetUser->carrierId();

                return $targetCarrierId !== null && $actorCarrierId->equals($targetCarrierId);
            }

            if (!$targetUser->highestRole()->isFacilityScoped() || $targetFacility === null) {
                return false;
            }

            if ($targetFacility->carrierId === null) {
                return false;
            }

            return $actorCarrierId->equals($targetFacility->carrierId);
        }

        if ($actor->highestRole() === UserRole::RegionalLead) {
            if (!$targetUser->highestRole()->isFacilityScoped() || $targetFacility === null) {
                return false;
            }

            $actorCarrierId = $actor->carrierId();
            if (
                $actorCarrierId === null
                || $targetFacility->carrierId === null
                || !$actorCarrierId->equals($targetFacility->carrierId)
                || $this->regionalLeadScopeLookup === null
            ) {
                return false;
            }

            return $this->regionalLeadScopeLookup->isFacilityAssigned($actor->getActorUserId(), $targetFacility->id);
        }

        if ($actor->highestRole() === UserRole::Leitung) {
            if (!$targetUser->highestRole()->isFacilityScoped()) {
                return false;
            }

            $actorFacilityId = $actor->getFacilityId();
            $targetFacilityId = $targetUser->getFacilityId();

            return $actorFacilityId !== null
                && $targetFacilityId !== null
                && $actorFacilityId->equals($targetFacilityId);
        }

        return false;
    }

    /**
     * @param list<Permission> $delegatedPermissions
     */
    public function assertCanCreateUser(
        AuthenticatedActorInterface $actor,
        UserRole $targetRole,
        ?CarrierId $targetCarrierId,
        ?FacilitySummary $targetFacility,
        array $delegatedPermissions = [],
        ?PermissionGroupEntity $permissionGroup = null,
    ): void {
        if (!$this->canManageTargetRole($actor, $targetRole)) {
            throw new PrivilegeEscalationException(sprintf('Keine Berechtigung zum Anlegen von Konten mit Rolle "%s".', $targetRole->label()));
        }

        $this->assertScopeOwnership($actor, $targetRole, $targetCarrierId, $targetFacility);
        $this->assertCanGrantDelegatedPermissions($actor, $targetRole, $delegatedPermissions);
        $this->assertCanAssignPermissionGroup($actor, $targetRole, $permissionGroup);
    }

    /**
     * @param list<Permission> $delegatedPermissions
     */
    public function assertCanModifyUser(
        AuthenticatedActorInterface $actor,
        UserEntity $targetUser,
        ?FacilitySummary $currentTargetFacility,
        UserRole $newRole,
        ?CarrierId $newCarrierId,
        ?FacilitySummary $newTargetFacility,
        array $delegatedPermissions,
        ?PermissionGroupEntity $permissionGroup,
        int $activeSuperAdminCount,
    ): void {
        if (!$this->canManageUser($actor, $targetUser, $currentTargetFacility)) {
            throw new PrivilegeEscalationException('Keine Berechtigung zur Bearbeitung dieses Benutzerkontos.');
        }

        if (!$this->canManageTargetRole($actor, $newRole)) {
            throw new PrivilegeEscalationException(sprintf('Keine Berechtigung zur Zuweisung der Rolle "%s".', $newRole->label()));
        }

        if ($targetUser->isAnonymized()) {
            throw new \InvalidArgumentException('Ein bereits anonymisiertes Benutzerkonto kann nicht mehr bearbeitet werden.');
        }

        if ($targetUser->isSuperAdmin() && $targetUser->isActive() && $newRole !== UserRole::SuperAdmin && $activeSuperAdminCount <= 1) {
            throw LastSuperAdminProtectionException::cannotModifyLastActiveSuperAdmin();
        }

        $this->assertScopeOwnership($actor, $newRole, $newCarrierId, $newTargetFacility);
        $this->assertCanGrantDelegatedPermissions($actor, $newRole, $delegatedPermissions);

        $permissionGroupChanged = $permissionGroup?->getId() !== $targetUser->getPermissionGroupIdString();
        $roleChanged = $newRole !== $targetUser->highestRole();
        if ($permissionGroupChanged || $roleChanged) {
            $this->assertCanAssignPermissionGroup($actor, $newRole, $permissionGroup);
        }
    }

    public function assertCanToggleActive(
        AuthenticatedActorInterface $actor,
        UserEntity $targetUser,
        ?FacilitySummary $targetFacility,
        bool $desiredActive,
        int $activeSuperAdminCount,
    ): void {
        if (!$this->canManageUser($actor, $targetUser, $targetFacility)) {
            throw new PrivilegeEscalationException('Keine Berechtigung zum Aendern des Status dieses Benutzerkontos.');
        }

        if ($targetUser->isAnonymized()) {
            throw new \InvalidArgumentException('Ein bereits anonymisiertes Benutzerkonto kann nicht aktiviert oder deaktiviert werden.');
        }

        if (!$desiredActive && $targetUser->getId()->equals($actor->getActorUserId())) {
            throw new \InvalidArgumentException('Das eigene Benutzerkonto kann nicht deaktiviert werden.');
        }

        if (!$desiredActive && $targetUser->isSuperAdmin() && $targetUser->isActive() && $activeSuperAdminCount <= 1) {
            throw LastSuperAdminProtectionException::cannotModifyLastActiveSuperAdmin();
        }
    }

    public function assertCanDeleteUser(
        AuthenticatedActorInterface $actor,
        UserEntity $targetUser,
        ?FacilitySummary $targetFacility,
        int $activeSuperAdminCount,
    ): void {
        if (!$this->canManageUser($actor, $targetUser, $targetFacility)) {
            throw new PrivilegeEscalationException('Keine Berechtigung zum Loeschen dieses Benutzerkontos.');
        }

        if ($targetUser->getId()->equals($actor->getActorUserId())) {
            throw new \InvalidArgumentException('Das eigene Benutzerkonto kann nicht geloescht werden.');
        }

        if ($targetUser->isSuperAdmin() && $targetUser->isActive() && $activeSuperAdminCount <= 1) {
            throw LastSuperAdminProtectionException::cannotModifyLastActiveSuperAdmin();
        }
    }

    /**
     * @param list<Permission> $delegatedPermissions
     */
    public function assertCanGrantDelegatedPermissions(
        AuthenticatedActorInterface $actor,
        UserRole $targetRole,
        array $delegatedPermissions,
    ): void {
        if ($delegatedPermissions === []) {
            return;
        }

        if ($targetRole === UserRole::Carrier && !$actor->isSystemAdmin()) {
            throw new PrivilegeEscalationException('Schreibrechte fuer Traeger duerfen ausschliesslich von Admins oder Superadmins vergeben werden.');
        }

        foreach ($delegatedPermissions as $permission) {
            if (!DelegationCeiling::isDelegatableForRole($targetRole, $permission)) {
                throw new PrivilegeEscalationException(sprintf('Die Berechtigung "%s" ueberschreitet die zulaessige Delegationsgrenze fuer Rolle "%s".', $permission->value, $targetRole->label()));
            }

            if (!$actor->hasEffectivePermission($permission)) {
                throw new PrivilegeEscalationException(sprintf('Sie koennen die Berechtigung "%s" nicht delegieren, da Sie diese selbst nicht besitzen.', $permission->value));
            }
        }
    }

    public function assertCanAssignPermissionGroup(
        AuthenticatedActorInterface $actor,
        UserRole $targetRole,
        ?PermissionGroupEntity $permissionGroup,
    ): void {
        if ($permissionGroup === null) {
            return;
        }

        if (!$actor->isSystemAdmin()) {
            throw new PrivilegeEscalationException('Nur Admins oder Superadmins duerfen benutzerdefinierte Berechtigungsgruppen zuweisen.');
        }

        if ($permissionGroup->getTargetRole() !== $targetRole) {
            throw new \InvalidArgumentException(sprintf('Berechtigungsgruppe "%s" passt nicht zur Zielrolle "%s".', $permissionGroup->getName(), $targetRole->label()));
        }

        foreach ($permissionGroup->getPermissions() as $permission) {
            if (!$actor->hasEffectivePermission($permission)) {
                throw new PrivilegeEscalationException(sprintf('Berechtigungsgruppe enthaelt "%s", das der aktuelle Benutzer selbst nicht besitzt.', $permission->value));
            }
        }
    }

    /**
     * @return list<Permission>
     */
    public function delegatablePermissionsGrantableByActor(AuthenticatedActorInterface $actor, UserRole $targetRole): array
    {
        if (!$this->canManageTargetRole($actor, $targetRole)) {
            return [];
        }

        if ($targetRole === UserRole::Carrier && !$actor->isSystemAdmin()) {
            return [];
        }

        $grantable = [];
        foreach (DelegationCeiling::delegatablePermissionsForRole($targetRole) as $permission) {
            if ($actor->hasEffectivePermission($permission)) {
                $grantable[] = $permission;
            }
        }

        return $grantable;
    }

    private function assertScopeOwnership(
        AuthenticatedActorInterface $actor,
        UserRole $targetRole,
        ?CarrierId $targetCarrierId,
        ?FacilitySummary $targetFacility,
    ): void {
        if ($actor->isSystemAdmin()) {
            return;
        }

        if ($actor->highestRole() === UserRole::Carrier) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId === null) {
                throw new PrivilegeEscalationException('Traeger-Konto besitzt keine gueltige Traegerzuordnung.');
            }

            if ($targetRole === UserRole::RegionalLead) {
                if ($targetCarrierId === null || !$actorCarrierId->equals($targetCarrierId) || $targetFacility !== null) {
                    throw new PrivilegeEscalationException('Traeger duerfen Regionalleitungen ausschliesslich fuer den eigenen Traeger verwalten.');
                }

                return;
            }

            if (!$targetRole->isFacilityScoped() || $targetFacility === null) {
                throw new PrivilegeEscalationException('Traeger duerfen nur Regionalleitungen oder einrichtungsbezogene Konten in eigenen Einrichtungen verwalten.');
            }

            if ($targetFacility->carrierId === null || !$actorCarrierId->equals($targetFacility->carrierId)) {
                throw new PrivilegeEscalationException('Kein Zugriff auf Benutzerkonten dieser Einrichtung (anderer Traeger oder eigenstaendig).');
            }

            return;
        }

        if ($actor->highestRole() === UserRole::RegionalLead) {
            if (!$targetRole->isFacilityScoped() || $targetFacility === null || $targetCarrierId !== null) {
                throw new PrivilegeEscalationException('Regionalleitungen duerfen ausschliesslich einrichtungsbezogene Konten in zugewiesenen Einrichtungen verwalten.');
            }

            $actorCarrierId = $actor->carrierId();
            if (
                $actorCarrierId === null
                || $targetFacility->carrierId === null
                || !$actorCarrierId->equals($targetFacility->carrierId)
                || $this->regionalLeadScopeLookup === null
                || !$this->regionalLeadScopeLookup->isFacilityAssigned($actor->getActorUserId(), $targetFacility->id)
            ) {
                throw new PrivilegeEscalationException('Kein Zugriff auf Benutzerkonten dieser Einrichtung (nicht dem eigenen Regionalbereich zugeordnet).');
            }

            return;
        }

        if ($actor->highestRole() === UserRole::Leitung) {
            if (!$targetRole->isFacilityScoped() || $targetFacility === null || $targetCarrierId !== null) {
                throw new PrivilegeEscalationException('Die Einrichtungsleitung darf nur Konten der eigenen Einrichtung verwalten.');
            }

            $actorFacilityId = $actor->getFacilityId();
            if ($actorFacilityId === null || !$actorFacilityId->equals($targetFacility->id)) {
                throw new PrivilegeEscalationException('Kein Zugriff auf Benutzerkonten einer fremden Einrichtung.');
            }

            return;
        }

        throw new PrivilegeEscalationException('Keine Berechtigung zur Benutzerverwaltung.');
    }
}
