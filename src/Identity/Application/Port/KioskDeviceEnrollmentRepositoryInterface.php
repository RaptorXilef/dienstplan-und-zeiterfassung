<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\KioskDeviceEnrollmentEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

interface KioskDeviceEnrollmentRepositoryInterface
{
    /**
     * @return list<FacilityId>
     */
    public function findActiveFacilityIdsForDevice(
        string $deviceTokenHash,
        \DateTimeImmutable $now,
    ): array;

    /**
     * @return list<KioskDeviceEnrollmentEntity>
     */
    public function findActiveForDeviceAndFacility(
        string $deviceTokenHash,
        FacilityId $facilityId,
        \DateTimeImmutable $now,
    ): array;

    public function findOne(
        string $deviceTokenHash,
        FacilityId $facilityId,
        UserId $userId,
    ): ?KioskDeviceEnrollmentEntity;

    public function countByUserId(UserId $userId): int;

    public function save(KioskDeviceEnrollmentEntity $enrollment): void;

    public function delete(KioskDeviceEnrollmentEntity $enrollment): void;

    public function deleteAllForUser(UserId $userId): int;

    public function deleteExpired(\DateTimeImmutable $now): int;
}
