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
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\LastSuperAdminProtectionException;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ClockInterface;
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
        private ?ClockInterface $clock = null,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
        private AccountLifecyclePolicy $lifecyclePolicy = new AccountLifecyclePolicy(),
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

        // Validate optional Admin/SuperAdmin email update
        $oldEmail = $user->getEmail();
        $normalizedNewEmail = null;
        if ($command->email !== null) {
            try {
                $candidateEmail = UserEntity::normalizeEmail($command->email);
            } catch (\InvalidArgumentException) {
                throw new \InvalidArgumentException('Bitte geben Sie eine gueltige E-Mail-Adresse ein.');
            }

            if ($candidateEmail !== $oldEmail) {
                if (!$this->userManagementPolicy->canChangeUserEmail($command->actor, $user, $currentFacility)) {
                    throw new PrivilegeEscalationException('Nur Admins oder Superadmins duerfen die E-Mail-Adresse eines Benutzerkontos aendern.');
                }

                $existing = $this->userRepository->findByEmail($candidateEmail);
                if ($existing !== null && !$existing->getId()->equals($user->getId())) {
                    throw new \InvalidArgumentException(sprintf('Die E-Mail-Adresse "%s" wird bereits von einem anderen Benutzerkonto verwendet.', $candidateEmail));
                }

                $normalizedNewEmail = $candidateEmail;
            }
        }

        // Validate optional lifecycle changes (accessEndDate / scheduledDeletionAt / deactivationReason)
        $resolvedAccessEndDate = $user->getAccessEndDate();
        $resolvedScheduledDeletionAt = $user->getScheduledDeletionAt();
        $resolvedDeactivationReason = $user->getDeactivationReason();

        if ($command->updateLifecycle) {
            $isSuperAdminAfterUpdate = $user->isSuperAdmin() || $command->role === UserRole::SuperAdmin;
            if ($isSuperAdminAfterUpdate && ($command->accessEndDate !== null || $command->scheduledDeletionAt !== null)) {
                if ($user->isSuperAdmin() && $activeSuperAdminCount <= 1) {
                    throw LastSuperAdminProtectionException::cannotModifyLastActiveSuperAdmin();
                }
                if ($command->scheduledDeletionAt !== null) {
                    throw new \InvalidArgumentException('Fuer Superadmin-Konten kann kein automatisches Loeschdatum festgelegt werden.');
                }
            }

            $resolvedAccessEndDate = $command->accessEndDate?->setTime(0, 0, 0);
            $resolvedDeactivationReason = $command->deactivationReason;

            if ($command->scheduledDeletionAt !== null) {
                $resolvedScheduledDeletionAt = $command->scheduledDeletionAt->setTime(0, 0, 0);
            } elseif ($resolvedAccessEndDate !== null && !$isSuperAdminAfterUpdate) {
                $retentionYears = $command->retentionYears ?? AccountLifecyclePolicy::DEFAULT_RETENTION_YEARS;
                $resolvedScheduledDeletionAt = $this->lifecyclePolicy->calculateScheduledDeletionAt($resolvedAccessEndDate, $retentionYears);
            } else {
                $resolvedScheduledDeletionAt = null;
            }

            $this->lifecyclePolicy->assertValidScheduledDeletionAt($resolvedScheduledDeletionAt, $resolvedAccessEndDate);
        }

        if ($command->newPlainPassword !== null && $command->newPlainPassword !== '') {
            if (mb_strlen($command->newPlainPassword) < CreateUserHandler::MIN_PASSWORD_LENGTH) {
                throw new \InvalidArgumentException(sprintf('Password must be at least %d characters long.', CreateUserHandler::MIN_PASSWORD_LENGTH));
            }
        }

        $previousDelegated = $user->getDelegatedPermissionValues();
        sort($previousDelegated);

        if ($normalizedNewEmail !== null) {
            $user->changeEmail($normalizedNewEmail);
            $user->clearPendingEmailChange();
        }

        if ($command->isFictionalEmail !== null) {
            $user->setFictionalEmail($command->isFictionalEmail);
        }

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

        if ($command->updateLifecycle) {
            $user->configureLifecycle(
                accessEndDate: $resolvedAccessEndDate,
                scheduledDeletionAt: $resolvedScheduledDeletionAt,
                deactivationReason: $resolvedDeactivationReason,
            );
        }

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
                'isFictionalEmail' => $user->isFictionalEmail(),
                'role' => $user->highestRole()->value,
                'facilityId' => $user->getFacilityIdString(),
                'carrierId' => $user->getCarrierIdString(),
                'permissionGroupId' => $user->getPermissionGroupIdString(),
                'passwordChanged' => $command->newPlainPassword !== null && $command->newPlainPassword !== '',
                'accessEndDate' => $user->getAccessEndDateIso(),
                'scheduledDeletionAt' => $user->getScheduledDeletionAtIso(),
            ],
        );

        if ($normalizedNewEmail !== null) {
            $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::UserEmailChangedByAdmin,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'old_email' => $oldEmail,
                    'new_email' => $normalizedNewEmail,
                    'changed_by_user_id' => $command->actor->getActorUserId()->toString(),
                    'changed_by_email' => $command->actor->getEmail(),
                    'changed_at' => $now->format(\DateTimeInterface::ATOM),
                    'mfa_and_passkeys_preserved' => true,
                ],
            );
        }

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
