<?php

declare(strict_types=1);

namespace App\Identity\Application\CreateUser;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\StaffLinkScopeValidator;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class CreateUserHandler
{
    public const int MIN_PASSWORD_LENGTH = 10;

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private PermissionGroupRepositoryInterface $permissionGroupRepository,
        private IdGeneratorInterface $idGenerator,
        private UserPasswordHasherInterface $passwordHasher,
        private SecurityAuditLogger $auditLogger,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
        private ?RegionalLeadScopeManagerInterface $regionalLeadScopeManager = null,
        private StaffLinkScopeValidator $staffLinkScopeValidator = new StaffLinkScopeValidator(),
    ) {
    }

    public function handle(CreateUserCommand $command): UserEntity
    {
        $normalizedEmail = UserEntity::normalizeEmail($command->email);

        if (mb_strlen($command->plainPassword) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Password must be at least %d characters long.', self::MIN_PASSWORD_LENGTH));
        }

        if ($this->userRepository->findByEmail($normalizedEmail) !== null) {
            throw new \InvalidArgumentException(sprintf('A user account with email "%s" already exists.', $normalizedEmail));
        }

        $targetFacility = null;
        if ($command->role->isFacilityScoped()) {
            if ($command->facilityId === null) {
                throw new \InvalidArgumentException(sprintf('Role "%s" requires a facilityId.', $command->role->value));
            }

            $targetFacility = $this->facilityDirectory->findSummaryById($command->facilityId);
            if ($targetFacility === null) {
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

        /** @var list<FacilityId> $normalizedRegionalFacilityIds */
        $normalizedRegionalFacilityIds = [];
        if ($command->role->isRegionalScoped()) {
            if ($command->carrierId === null) {
                throw new \InvalidArgumentException('Role "ROLE_REGIONAL_LEAD" requires a carrierId.');
            }

            if ($this->carrierDirectory->findById($command->carrierId) === null) {
                throw new \InvalidArgumentException(sprintf('Carrier "%s" does not exist.', $command->carrierId->toString()));
            }

            /** @var array<string, FacilityId> $deduped */
            $deduped = [];
            foreach ($command->regionalFacilityIds as $regionalFacilityId) {
                $deduped[$regionalFacilityId->toString()] = $regionalFacilityId;
            }
            $normalizedRegionalFacilityIds = array_values($deduped);

            if ($normalizedRegionalFacilityIds === []) {
                throw new \InvalidArgumentException('Fuer die Rolle Regionalleitung muss mindestens eine Einrichtung des zugehoerigen Traegers ausgewaehlt werden.');
            }

            foreach ($normalizedRegionalFacilityIds as $regionalFacilityId) {
                $regionalFacility = $this->facilityDirectory->findSummaryById($regionalFacilityId);
                if ($regionalFacility === null) {
                    throw new \InvalidArgumentException(sprintf('Facility "%s" does not exist.', $regionalFacilityId->toString()));
                }

                if ($regionalFacility->carrierId === null || !$regionalFacility->carrierId->equals($command->carrierId)) {
                    if ($command->actor !== null && !$command->actor->isSystemAdmin()) {
                        throw new PrivilegeEscalationException('Keine Berechtigung zur Zuordnung dieser Einrichtung (anderer Traeger oder eigenstaendig).');
                    }

                    throw new \InvalidArgumentException(sprintf('Einrichtung "%s" gehoert nicht zum ausgewaehlten Traeger.', $regionalFacility->name));
                }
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

        if ($command->actor !== null) {
            $this->userManagementPolicy->assertCanCreateUser(
                actor: $command->actor,
                targetRole: $command->role,
                targetCarrierId: $command->carrierId,
                targetFacility: $targetFacility,
                delegatedPermissions: $command->delegatedPermissions,
                permissionGroup: $permissionGroup,
            );
        }

        if ($command->actor !== null && $command->linkedStaffId !== null) {
            $this->staffLinkScopeValidator->assertCanLinkStaff(
                actor: $command->actor,
                targetRole: $command->role,
                targetFacilityId: $command->role->isFacilityScoped() ? $command->facilityId : null,
                targetFacility: $targetFacility,
                targetCarrierId: ($command->role->isCarrierScoped() || $command->role->isRegionalScoped()) ? $command->carrierId : null,
                linkedStaffId: $command->linkedStaffId,
            );
        }

        $user = new UserEntity(
            id: $this->idGenerator->generateUserId(),
            email: $normalizedEmail,
            displayName: $command->displayName,
            passwordHash: 'pending',
            role: $command->role,
            facilityId: $command->role->isFacilityScoped() ? $command->facilityId : null,
            linkedStaffId: $command->linkedStaffId,
            allowedAreaIds: $command->role === UserRole::Planer ? $command->allowedAreaIds : [],
            isActive: $command->isActive,
            carrierId: ($command->role->isCarrierScoped() || $command->role->isRegionalScoped()) ? $command->carrierId : null,
            permissionGroup: $permissionGroup,
            delegatedPermissions: $command->delegatedPermissions,
            isFictionalEmail: $command->isFictionalEmail,
            mustChangePassword: $command->mustChangePassword,
        );

        $user->setPasswordHash($this->passwordHasher->hashPassword($user, $command->plainPassword));
        $this->userRepository->save($user);

        if ($command->role->isRegionalScoped()) {
            if ($this->regionalLeadScopeManager === null) {
                throw new \LogicException('RegionalLeadScopeManagerInterface is required to persist ROLE_REGIONAL_LEAD assignments.');
            }

            $this->regionalLeadScopeManager->replaceAssignedFacilities($user->getId(), $normalizedRegionalFacilityIds);
        }

        if ($command->actor !== null) {
            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::UserCreated,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'email' => $user->getEmail(),
                    'isFictionalEmail' => $user->isFictionalEmail(),
                    'mustChangePassword' => $user->mustChangePassword(),
                    'role' => $user->highestRole()->value,
                    'facilityId' => $user->getFacilityIdString(),
                    'carrierId' => $user->getCarrierIdString(),
                    'regionalFacilityIds' => array_map(
                        static fn (FacilityId $id): string => $id->toString(),
                        $normalizedRegionalFacilityIds,
                    ),
                    'permissionGroupId' => $user->getPermissionGroupIdString(),
                    'delegatedPermissions' => Permission::toStrings($user->getDelegatedPermissions()),
                    ...$command->auditMetadata,
                ],
            );
        }

        return $user;
    }
}
