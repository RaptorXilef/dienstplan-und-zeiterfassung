<?php

declare(strict_types=1);

namespace App\Identity\Application\PromoteUser;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\StaffHomeFacilityLookupInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\StaffLinkScopeValidator;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;

final readonly class PromoteUserHandler
{
    /** @var list<UserRole> */
    private const array PROMOTABLE_ROLES = [
        UserRole::Leitung,
        UserRole::RegionalLead,
        UserRole::Carrier,
    ];

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private SecurityAuditLogger $auditLogger,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
        private ?RegionalLeadScopeManagerInterface $regionalLeadScopeManager = null,
        private ?LeadApproverManagerInterface $leadApproverManager = null,
        private ?StaffHomeFacilityLookupInterface $staffHomeFacilityLookup = null,
        private StaffLinkScopeValidator $staffLinkScopeValidator = new StaffLinkScopeValidator(),
    ) {
    }

    /**
     * @return list<UserRole>
     */
    public function promotableTargetRolesFor(
        AuthenticatedActorInterface $actor,
        UserEntity $targetUser,
        ?FacilitySummary $currentFacility,
    ): array {
        if (
            !$actor->isActive()
            || $targetUser->isAnonymized()
            || $targetUser->getId()->equals($actor->getActorUserId())
            || !$actor->hasEffectivePermission(Permission::AccountManageLeitung)
            || !$this->userManagementPolicy->canManageUser($actor, $targetUser, $currentFacility)
        ) {
            return [];
        }

        $currentRole = $targetUser->highestRole();
        $effectiveCarrierId = $currentFacility->carrierId ?? $targetUser->carrierId();

        $allowed = [];
        foreach (self::PROMOTABLE_ROLES as $candidate) {
            if ($candidate->rank() <= $currentRole->rank()) {
                continue;
            }

            if (!$this->userManagementPolicy->canManageTargetRole($actor, $candidate)) {
                continue;
            }

            if (
                ($candidate === UserRole::RegionalLead || $candidate === UserRole::Carrier)
                && $effectiveCarrierId === null
                && !$actor->isSystemAdmin()
            ) {
                continue;
            }

            $allowed[] = $candidate;
        }

        return $allowed;
    }

    public function handle(PromoteUserCommand $command): UserEntity
    {
        $user = $this->userRepository->findById($command->targetUserId);
        if ($user === null) {
            throw new \InvalidArgumentException(sprintf('Benutzerkonto "%s" wurde nicht gefunden.', $command->targetUserId->toString()));
        }

        if ($user->isAnonymized()) {
            throw new \InvalidArgumentException('Ein bereits anonymisiertes Benutzerkonto kann nicht aufgestuft werden.');
        }

        if ($user->getId()->equals($command->actor->getActorUserId())) {
            throw new PrivilegeEscalationException('Das eigene Benutzerkonto kann nicht selbst aufgestuft werden.');
        }

        if (!$command->actor->hasEffectivePermission(Permission::AccountManageLeitung)) {
            throw new PrivilegeEscalationException('Keine Berechtigung fuer einen Rollen-Aufstieg.');
        }

        $currentFacility = $user->getFacilityId() !== null
            ? $this->facilityDirectory->findSummaryById($user->getFacilityId())
            : null;

        if (!$this->userManagementPolicy->canManageUser($command->actor, $user, $currentFacility)) {
            throw new PrivilegeEscalationException('Keine Berechtigung zur Verwaltung dieses Benutzerkontos.');
        }

        if (!in_array($command->targetRole, self::PROMOTABLE_ROLES, true)) {
            throw new PrivilegeEscalationException(sprintf('Rolle "%s" ist kein gueltiges Ziel fuer einen Organisations-Aufstieg.', $command->targetRole->label()));
        }

        if (!$this->userManagementPolicy->canManageTargetRole($command->actor, $command->targetRole)) {
            throw new PrivilegeEscalationException(sprintf('Keine Berechtigung zum Aufstieg auf Rolle "%s".', $command->targetRole->label()));
        }

        if ($command->targetRole->rank() <= $user->highestRole()->rank()) {
            throw new \InvalidArgumentException(sprintf('Die Zielrolle "%s" muss ueber der aktuellen Rolle "%s" liegen.', $command->targetRole->label(), $user->highestRole()->label()));
        }

        $effectiveCurrentCarrierId = $currentFacility->carrierId ?? $user->carrierId();
        $newFacility = null;
        $newCarrierId = null;
        $newLinkedStaffId = null;
        /** @var list<FacilityId> $normalizedRegionalFacilityIds */
        $normalizedRegionalFacilityIds = [];

        $mode = trim($command->staffLinkMode);
        if (!in_array($mode, [PromoteUserCommand::STAFF_LINK_KEEP, PromoteUserCommand::STAFF_LINK_DETACH], true)) {
            throw new \InvalidArgumentException('Ungueltiger Modus fuer die Mitarbeiter-Verknuepfung.');
        }

        if ($command->targetRole === UserRole::Leitung) {
            $targetFacilityId = $command->targetFacilityId ?? $user->getFacilityId();
            if ($targetFacilityId === null) {
                throw new \InvalidArgumentException('Fuer den Aufstieg zur Einrichtungsleitung muss eine Einrichtung ausgewaehlt werden.');
            }

            $newFacility = $this->facilityDirectory->findSummaryById($targetFacilityId);
            if ($newFacility === null) {
                throw new \InvalidArgumentException(sprintf('Einrichtung "%s" existiert nicht.', $targetFacilityId->toString()));
            }

            $isSameFacility = $currentFacility !== null && $currentFacility->id->equals($newFacility->id);
            if (!$isSameFacility && $currentFacility !== null) {
                if (
                    $currentFacility->carrierId === null
                    || $newFacility->carrierId === null
                    || !$currentFacility->carrierId->equals($newFacility->carrierId)
                ) {
                    throw new PrivilegeEscalationException('Ein Einrichtungswechsel beim Rollen-Aufstieg ist nur innerhalb desselben Traegers zulaessig.');
                }
            }
        } elseif ($command->targetRole === UserRole::RegionalLead) {
            $newCarrierId = $command->actor->highestRole() === UserRole::Carrier
                ? $command->actor->carrierId()
                : ($command->targetCarrierId ?? $effectiveCurrentCarrierId);

            if ($newCarrierId === null) {
                throw new \InvalidArgumentException('Fuer den Aufstieg zur Regionalleitung ist eine Traegerzuordnung erforderlich.');
            }

            if ($this->carrierDirectory->findById($newCarrierId) === null) {
                throw new \InvalidArgumentException(sprintf('Traeger "%s" existiert nicht.', $newCarrierId->toString()));
            }

            if ($effectiveCurrentCarrierId !== null && !$effectiveCurrentCarrierId->equals($newCarrierId)) {
                throw new PrivilegeEscalationException('Der Aufstieg zur Regionalleitung ist nur innerhalb desselben Traegers zulaessig.');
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
                    throw new \InvalidArgumentException(sprintf('Einrichtung "%s" existiert nicht.', $regionalFacilityId->toString()));
                }

                if ($regionalFacility->carrierId === null || !$regionalFacility->carrierId->equals($newCarrierId)) {
                    throw new PrivilegeEscalationException(sprintf('Einrichtung "%s" gehoert nicht zum zugehoerigen Traeger.', $regionalFacility->name));
                }
            }
        } elseif ($command->targetRole === UserRole::Carrier) {
            $newCarrierId = $command->targetCarrierId ?? $effectiveCurrentCarrierId;
            if ($newCarrierId === null) {
                throw new \InvalidArgumentException('Fuer den Aufstieg zur Traeger-Rolle ist eine Traegerzuordnung erforderlich.');
            }

            if ($this->carrierDirectory->findById($newCarrierId) === null) {
                throw new \InvalidArgumentException(sprintf('Traeger "%s" existiert nicht.', $newCarrierId->toString()));
            }

            if ($effectiveCurrentCarrierId !== null && !$effectiveCurrentCarrierId->equals($newCarrierId)) {
                throw new PrivilegeEscalationException('Der Aufstieg zur Traeger-Rolle ist nur innerhalb desselben Traegers zulaessig.');
            }
        }

        if ($mode === PromoteUserCommand::STAFF_LINK_KEEP && $user->getLinkedStaffId() !== null) {
            $existingLinkedStaffId = $user->getLinkedStaffId();
            if ($this->staffHomeFacilityLookup !== null) {
                $this->staffLinkScopeValidator->assertCanLinkStaff(
                    actor: $command->actor,
                    targetRole: $command->targetRole,
                    targetFacilityId: $newFacility?->id,
                    targetFacility: $newFacility,
                    targetCarrierId: $newCarrierId,
                    linkedStaffId: $existingLinkedStaffId,
                );
            } elseif ($command->targetRole === UserRole::Leitung) {
                $sameFacility = $currentFacility !== null && $currentFacility->id->equals($newFacility->id);
                $sameCarrier = $currentFacility?->carrierId !== null
                    && $newFacility->carrierId !== null
                    && $currentFacility->carrierId->equals($newFacility->carrierId);
                if (!$sameFacility && !$sameCarrier) {
                    throw new \InvalidArgumentException('Die Mitarbeiter-Verknuepfung kann nur innerhalb derselben Einrichtung oder desselben Traegers beibehalten werden.');
                }
            } elseif ($effectiveCurrentCarrierId === null || $newCarrierId === null || !$effectiveCurrentCarrierId->equals($newCarrierId)) {
                throw new \InvalidArgumentException('Die Mitarbeiter-Verknuepfung kann nur innerhalb desselben Traegers beibehalten werden.');
            }

            $newLinkedStaffId = $existingLinkedStaffId;
        } else {
            $newLinkedStaffId = null;
        }

        $activeSuperAdminCount = $this->userRepository->countActiveSuperAdmins();
        $this->userManagementPolicy->assertCanModifyUser(
            actor: $command->actor,
            targetUser: $user,
            currentTargetFacility: $currentFacility,
            newRole: $command->targetRole,
            newCarrierId: $newCarrierId,
            newTargetFacility: $newFacility,
            delegatedPermissions: [],
            permissionGroup: null,
            activeSuperAdminCount: $activeSuperAdminCount,
        );

        $previousRole = $user->highestRole();
        $previousFacilityId = $user->getFacilityIdString();
        $previousLinkedStaffId = $user->getLinkedStaffIdString();
        $previousCarrierId = $user->getCarrierIdString();

        // Preserves email, isFictionalEmail, passwordHash, TOTP secret & recovery codes,
        // passkeys, avatarFilename, themePreference, preferredWorkLocation, and kioskPinHash.
        // Automatically clears stale allowedAreaIds, incompatible permissionGroup, and invalid delegatedPermissions.
        $user->assignRoleAndScope(
            role: $command->targetRole,
            facilityId: $newFacility?->id,
            linkedStaffId: $newLinkedStaffId,
            allowedAreaIds: [],
            carrierId: $newCarrierId,
        );

        $this->userRepository->save($user);

        if ($command->targetRole === UserRole::RegionalLead) {
            if ($this->regionalLeadScopeManager === null) {
                throw new \LogicException('RegionalLeadScopeManagerInterface is required for promoting to ROLE_REGIONAL_LEAD.');
            }

            $this->regionalLeadScopeManager->replaceAssignedFacilities($user->getId(), $normalizedRegionalFacilityIds);
            $this->leadApproverManager?->clearForUserExceptFacilities($user->getId(), $normalizedRegionalFacilityIds);
        } else {
            $this->regionalLeadScopeManager?->clearAssignedFacilities($user->getId());
            if ($command->targetRole !== UserRole::Carrier || $previousCarrierId !== $user->getCarrierIdString()) {
                $this->leadApproverManager?->clearForUser($user->getId());
            }
        }

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::UserPromoted,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'email' => $user->getEmail(),
                'previous_role' => $previousRole->value,
                'new_role' => $command->targetRole->value,
                'previous_facility_id' => $previousFacilityId,
                'new_facility_id' => $user->getFacilityIdString(),
                'carrier_id' => $user->getCarrierIdString() ?? $newFacility?->carrierId?->toString(),
                'previous_linked_staff_id' => $previousLinkedStaffId,
                'new_linked_staff_id' => $user->getLinkedStaffIdString(),
                'staff_link_preserved' => $previousLinkedStaffId !== null && $previousLinkedStaffId === $user->getLinkedStaffIdString(),
                'regional_facility_ids' => array_map(
                    static fn (FacilityId $fid): string => $fid->toString(),
                    $normalizedRegionalFacilityIds,
                ),
                'mfa_and_passkeys_preserved' => true,
            ],
        );

        return $user;
    }
}
