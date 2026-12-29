<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface UserRepositoryInterface
{
    public function findById(UserId $id): ?UserEntity;

    public function findByEmail(string $email): ?UserEntity;

    public function findByPendingEmailTokenHash(string $tokenHash): ?UserEntity;

    public function findActiveByPendingEmail(string $email, \DateTimeImmutable $now): ?UserEntity;

    /**
     * @return list<UserEntity>
     */
    public function findByFacilityId(FacilityId $facilityId): array;

    /**
     * @param list<FacilityId> $facilityIds
     *
     * @return list<UserEntity>
     */
    public function findByFacilityIds(array $facilityIds): array;

    /**
     * @param list<StaffId> $staffIds
     *
     * @return list<UserEntity>
     */
    public function findByFacilityAndLinkedStaffIds(FacilityId $facilityId, array $staffIds): array;

    /**
     * @return list<UserEntity>
     */
    public function findByCarrierId(CarrierId $carrierId): array;

    /**
     * @return list<UserEntity>
     */
    public function findAllOrdered(): array;

    /**
     * @return list<UserEntity>
     */
    public function findAllWithEncryptedTotpSecret(): array;

    public function countActiveSuperAdmins(): int;

    public function clearPermissionGroup(string $permissionGroupId): void;

    public function save(UserEntity $user): void;

    public function delete(UserEntity $user): void;
}
