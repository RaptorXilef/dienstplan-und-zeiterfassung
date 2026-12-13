<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;

interface UserRepositoryInterface
{
    public function findById(UserId $id): ?UserEntity;

    public function findByEmail(string $email): ?UserEntity;

    /**
     * @return list<UserEntity>
     */
    public function findByFacilityId(FacilityId $facilityId): array;

    /**
     * @return list<UserEntity>
     */
    public function findAllOrdered(): array;

    public function save(UserEntity $user): void;
}
