<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Identity\LinkedUserTransferSummary;
use App\Contracts\Identity\StaffUserTransferPortInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineStaffUserTransferAdapter implements StaffUserTransferPortInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {
    }

    public function findLinkedUserSummaryByStaff(FacilityId $facilityId, StaffId $staffId): ?LinkedUserTransferSummary
    {
        $user = $this->findLinkedUser($facilityId, $staffId);
        if ($user === null) {
            return null;
        }

        return new LinkedUserTransferSummary(
            userId: $user->getIdString(),
            email: $user->getEmail(),
            displayName: $user->getDisplayName(),
            roleValue: $user->highestRole()->value,
            roleLabel: $user->highestRole()->label(),
            isActive: $user->isActive(),
            isFictionalEmail: $user->isFictionalEmail(),
        );
    }

    public function relinkUserToTransferredStaff(
        FacilityId $sourceFacilityId,
        StaffId $sourceStaffId,
        FacilityId $targetFacilityId,
        StaffId $targetStaffId,
    ): ?UserId {
        $user = $this->findLinkedUser($sourceFacilityId, $sourceStaffId);
        if ($user === null) {
            return null;
        }

        $role = $user->highestRole();
        if (!$role->isFacilityScoped()) {
            return null;
        }

        // Preserve email, passwordHash, TOTP/MFA, passkeys, recovery codes, isFictionalEmail,
        // themePreference, preferredWorkLocation, avatarFilename, kioskPinHash, permissionGroup
        // and delegatedPermissions; clear stale planner allowedAreaIds from source facility.
        $user->assignRoleAndScope(
            role: $role,
            facilityId: $targetFacilityId,
            linkedStaffId: $targetStaffId,
            allowedAreaIds: [],
            carrierId: null,
        );

        $this->userRepository->save($user);

        return $user->getId();
    }

    private function findLinkedUser(FacilityId $facilityId, StaffId $staffId): ?UserEntity
    {
        foreach ($this->userRepository->findByFacilityId($facilityId) as $user) {
            if ($user->isAnonymized()) {
                continue;
            }

            $linkedStaff = $user->getLinkedStaffId();
            if ($linkedStaff !== null && $linkedStaff->equals($staffId)) {
                return $user;
            }
        }

        return null;
    }
}
