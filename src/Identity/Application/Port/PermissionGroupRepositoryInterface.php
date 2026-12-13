<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Contracts\Security\UserRole;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;

interface PermissionGroupRepositoryInterface
{
    public function findById(string $id): ?PermissionGroupEntity;

    public function findByCode(string $code): ?PermissionGroupEntity;

    /**
     * @return list<PermissionGroupEntity>
     */
    public function findAllOrdered(): array;

    /**
     * @return list<PermissionGroupEntity>
     */
    public function findByTargetRole(UserRole $role): array;

    public function save(PermissionGroupEntity $group): void;

    public function delete(PermissionGroupEntity $group): void;
}
