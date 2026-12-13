<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrinePermissionGroupRepository implements PermissionGroupRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?PermissionGroupEntity
    {
        return $this->entityManager->find(PermissionGroupEntity::class, $id);
    }

    public function findByCode(string $code): ?PermissionGroupEntity
    {
        $normalized = strtolower(trim($code));
        if ($normalized === '') {
            return null;
        }

        /** @var PermissionGroupEntity|null $group */
        $group = $this->entityManager
            ->createQueryBuilder()
            ->select('g')
            ->from(PermissionGroupEntity::class, 'g')
            ->where('g.code = :code')
            ->setParameter('code', $normalized)
            ->getQuery()
            ->getOneOrNullResult();

        return $group;
    }

    public function findAllOrdered(): array
    {
        /** @var list<PermissionGroupEntity> $groups */
        $groups = $this->entityManager
            ->createQueryBuilder()
            ->select('g')
            ->from(PermissionGroupEntity::class, 'g')
            ->orderBy('g.targetRole', 'ASC')
            ->addOrderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $groups;
    }

    public function findByTargetRole(UserRole $role): array
    {
        /** @var list<PermissionGroupEntity> $groups */
        $groups = $this->entityManager
            ->createQueryBuilder()
            ->select('g')
            ->from(PermissionGroupEntity::class, 'g')
            ->where('g.targetRole = :role')
            ->setParameter('role', $role)
            ->orderBy('g.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $groups;
    }

    public function save(PermissionGroupEntity $group): void
    {
        $this->entityManager->persist($group);
        $this->entityManager->flush();
    }

    public function delete(PermissionGroupEntity $group): void
    {
        $this->entityManager->remove($group);
        $this->entityManager->flush();
    }
}
