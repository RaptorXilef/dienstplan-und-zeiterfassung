<?php

declare(strict_types=1);

namespace App\Identity\Application\UpdateUser;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class UpdateUserHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private PermissionGroupRepositoryInterface $permissionGroupRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private SecurityAuditLogger $auditLogger,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
    ) {
    }

    public function handle(UpdateUserCommand $command): UserEntity
    {
        $user = $this->userRepository->findById($command->targetUserId);
        if ($user === null) {
            throw new \InvalidArgumentException(sprintf('User "%s" was not found.', $command->targetUserId->toString()));
        }

        $currentFacility = $user->getFacilityId() !== null
            ? $this->facilityDirectory->findSummaryById($user->getFacilityId())
            : null;

        $newFacility = null;
        if ($command->role->isFacilityScoped()) {
            if ($command->facilityId === null) {
                throw new \InvalidArgumentException(sprintf('Role "%s" requires a facilityId.', $command->role->value));
            }

            $newFacility = $this->facilityDirectory->findSummaryById($command->facilityId);
            if ($newFacility === null) {
                throw new \InvalidArgumentException(sprintf('Facility "%s" does not exist.', $command->facilityId->toString()));
            }

            if ($command->role === UserRole::Planer && $command->allowedAreaIds !== []) {
                $validAreaIds = [];
                foreach ($this->facilityDirectory->findAreasByFacilityId($command->facilityId) as $area) {
                    $validAreaIds[$area->id->toString()] = true;
                }

                foreach ($command->allowedAreaIds as $allowedAreaId) {
                    if (!isset($validAreaIds[$allowedAreaId->toString()])) {
                        throw new \InvalidArgumentException(sprintf('Area "%s" does not belong to facility "%s".', $allowedAreaId->toString(), $command->facilityId->toString()));
                    }
                }
            }
        }

        if ($command->role->isCarrierScoped()) {
            if ($command->carrierId === null) {
                throw new \InvalidArgumentException('Role "ROLE_CARRIER" requires a carrierId.');
            }

            if ($this->carrierDirectory->findById($command->carrierId) === null) {
                throw new \InvalidArgumentException(sprintf('Carrier "%s" does not exist.', $command->carrierId->toString()));
            }
        }

        $permissionGroup = null;
        if ($command->permissionGroupId !== null && trim($command->permissionGroupId) !== '') {
            $permissionGroup = $this->permissionGroupRepository->findById(trim($command->permissionGroupId));
            if ($permissionGroup === null) {
                throw new \InvalidArgumentException(sprintf('Permission group "%s" does not exist.', $command->permissionGroupId));
            }

            if ($permissionGroup->getTargetRole() !== $command->role) {
                throw new \InvalidArgumentException(sprintf('Berechtigungsgruppe "%s" passt nicht zur Rolle "%s".', $permissionGroup->getName(), $command->role->label()));
            }
        }

        $activeSuperAdminCount = $this->userRepository->countActiveSuperAdmins();

        $this->userManagementPolicy->assertCanModifyUser(
            actor: $command->actor,
            targetUser: $user,
            currentTargetFacility: $currentFacility,
            newRole: $command->role,
            newCarrierId: $command->role->isCarrierScoped() ? $command->carrierId : null,
            newTargetFacility: $newFacility,
            delegatedPermissions: $command->delegatedPermissions,
            permissionGroup: $permissionGroup,
            activeSuperAdminCount: $activeSuperAdminCount,
        );

        if ($command->newPlainPassword !== null && $command->newPlainPassword !== '') {
            if (mb_strlen($command->newPlainPassword) < CreateUserHandler::MIN_PASSWORD_LENGTH) {
                throw new \InvalidArgumentException(sprintf('Password must be at least %d characters long.', CreateUserHandler::MIN_PASSWORD_LENGTH));
            }
        }

        $previousDelegated = $user->getDelegatedPermissionValues();
        sort($previousDelegated);

        $user->setDisplayName($command->displayName);
        $user->assignRoleAndScope(
            role: $command->role,
            facilityId: $command->role->isFacilityScoped() ? $command->facilityId : null,
            linkedStaffId: $command->role->isFacilityScoped() ? $command->linkedStaffId : null,
            allowedAreaIds: $command->role === UserRole::Planer ? $command->allowedAreaIds : [],
            carrierId: $command->role->isCarrierScoped() ? $command->carrierId : null,
        );
        $user->assignPermissionGroup($permissionGroup);
        $user->setDelegatedPermissions($command->delegatedPermissions);

        if ($command->newPlainPassword !== null && $command->newPlainPassword !== '') {
            $user->setPasswordHash($this->passwordHasher->hashPassword($user, $command->newPlainPassword));
        }

        $this->userRepository->save($user);

        $newDelegated = $user->getDelegatedPermissionValues();
        sort($newDelegated);

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::UserUpdated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'email' => $user->getEmail(),
                'role' => $user->highestRole()->value,
                'facilityId' => $user->getFacilityIdString(),
                'carrierId' => $user->getCarrierIdString(),
                'permissionGroupId' => $user->getPermissionGroupIdString(),
                'passwordChanged' => $command->newPlainPassword !== null && $command->newPlainPassword !== '',
            ],
        );

        if ($previousDelegated !== $newDelegated) {
            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::UserDelegatedPermissionsUpdated,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'email' => $user->getEmail(),
                    'previous' => $previousDelegated,
                    'current' => Permission::toStrings($user->getDelegatedPermissions()),
                ],
            );
        }

        return $user;
    }
}
