<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineFacilityNotificationRecipientLookup implements FacilityNotificationRecipientLookupInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private ?ClockInterface $clock = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
    ) {
    }

    public function findUserIdForLinkedStaff(FacilityId $facilityId, StaffId $staffId): ?UserId
    {
        $resolved = $this->findUserIdsForLinkedStaffIds($facilityId, [$staffId]);

        return $resolved[$staffId->toString()] ?? null;
    }

    public function findUserIdsForLinkedStaffIds(FacilityId $facilityId, array $staffIds): array
    {
        if ($staffIds === []) {
            return [];
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        /** @var array<string, UserId> $result */
        $result = [];
        $facilityCarrierLoaded = false;
        $facilityCarrierId = null;

        foreach ($this->userRepository->findByFacilityAndLinkedStaffIds($facilityId, $staffIds) as $user) {
            if (!$user->isEffectivelyActive($now)) {
                continue;
            }

            $linkedStaffId = $user->getLinkedStaffId();
            if ($linkedStaffId === null) {
                continue;
            }

            $userFacilityId = $user->getFacilityId();
            if ($userFacilityId === null || !$userFacilityId->equals($facilityId)) {
                $role = $user->highestRole();
                if (!in_array($role, [UserRole::Leitung, UserRole::RegionalLead, UserRole::Carrier], true)) {
                    continue;
                }

                if ($this->facilityDirectory !== null) {
                    if (!$facilityCarrierLoaded) {
                        $facilityCarrierId = $this->facilityDirectory->findSummaryById($facilityId)?->carrierId;
                        $facilityCarrierLoaded = true;
                    }
                    if ($facilityCarrierId === null) {
                        continue;
                    }

                    $userCarrierId = $role === UserRole::Leitung
                        ? ($userFacilityId !== null ? $this->facilityDirectory->findSummaryById($userFacilityId)?->carrierId : null)
                        : $user->carrierId();

                    if ($userCarrierId === null || !$userCarrierId->equals($facilityCarrierId)) {
                        continue;
                    }
                }
            }

            $staffKey = $linkedStaffId->toString();
            $result[$staffKey] ??= $user->getId();
        }

        return $result;
    }

    public function findPlannerAndLeitungUserIds(FacilityId $facilityId, ?AreaId $areaId): array
    {
        /** @var array<string, UserId> $recipients */
        $recipients = [];

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        foreach ($this->userRepository->findByFacilityId($facilityId) as $user) {
            if (!$user->isEffectivelyActive($now)) {
                continue;
            }

            $highestRole = $user->highestRole();
            if ($highestRole === UserRole::Leitung) {
                $userId = $user->getId();
                $recipients[$userId->toString()] = $userId;

                continue;
            }

            if ($highestRole !== UserRole::Planer) {
                continue;
            }

            $allowedAreaIds = $user->getAllowedAreaIds();
            if ($allowedAreaIds === []) {
                $userId = $user->getId();
                $recipients[$userId->toString()] = $userId;

                continue;
            }

            if ($areaId === null) {
                continue;
            }

            foreach ($allowedAreaIds as $allowedAreaId) {
                if ($allowedAreaId->equals($areaId)) {
                    $userId = $user->getId();
                    $recipients[$userId->toString()] = $userId;
                    break;
                }
            }
        }

        foreach ($this->findOptInAdminUserIds() as $adminUserId) {
            $recipients[$adminUserId->toString()] = $adminUserId;
        }

        return array_values($recipients);
    }

    public function findSensitiveFacilityRecipientIds(FacilityId $facilityId, ?AreaId $areaId): array
    {
        /** @var array<string, UserId> $recipients */
        $recipients = [];

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        foreach ($this->userRepository->findByFacilityId($facilityId) as $user) {
            if (!$user->isEffectivelyActive($now)) {
                continue;
            }

            if (!$user->hasEffectivePermission(Permission::ScheduleViewSensitive)) {
                continue;
            }

            $highestRole = $user->highestRole();
            if ($highestRole === UserRole::Leitung) {
                $userId = $user->getId();
                $recipients[$userId->toString()] = $userId;

                continue;
            }

            if ($highestRole !== UserRole::Planer) {
                continue;
            }

            $allowedAreaIds = $user->getAllowedAreaIds();
            if ($allowedAreaIds === []) {
                $userId = $user->getId();
                $recipients[$userId->toString()] = $userId;

                continue;
            }

            if ($areaId === null) {
                continue;
            }

            foreach ($allowedAreaIds as $allowedAreaId) {
                if ($allowedAreaId->equals($areaId)) {
                    $userId = $user->getId();
                    $recipients[$userId->toString()] = $userId;
                    break;
                }
            }
        }

        return array_values($recipients);
    }

    public function findOptInAdminUserIds(): array
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $recipients = [];

        foreach ($this->userRepository->findAllOrdered() as $user) {
            if (!$user->isEffectivelyActive($now)) {
                continue;
            }

            if (!$user->isSystemAdmin() || !$user->receivesAdminFacilityNotifications()) {
                continue;
            }

            $userId = $user->getId();
            $recipients[$userId->toString()] = $userId;
        }

        return array_values($recipients);
    }
}
