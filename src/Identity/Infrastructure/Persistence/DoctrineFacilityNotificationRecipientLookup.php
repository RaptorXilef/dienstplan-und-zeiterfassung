<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineFacilityNotificationRecipientLookup implements FacilityNotificationRecipientLookupInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {
    }

    public function findUserIdForLinkedStaff(FacilityId $facilityId, StaffId $staffId): ?UserId
    {
        foreach ($this->userRepository->findByFacilityId($facilityId) as $user) {
            if (!$user->isActive()) {
                continue;
            }

            $linkedStaffId = $user->getLinkedStaffId();
            if ($linkedStaffId !== null && $linkedStaffId->equals($staffId)) {
                return $user->getId();
            }
        }

        return null;
    }

    public function findPlannerAndLeitungUserIds(FacilityId $facilityId, ?AreaId $areaId): array
    {
        /** @var array<string, UserId> $recipients */
        $recipients = [];

        foreach ($this->userRepository->findByFacilityId($facilityId) as $user) {
            if (!$user->isActive()) {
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
}
