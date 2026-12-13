<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(UserId $id): ?UserEntity
    {
        return $this->entityManager->find(UserEntity::class, $id->toString());
    }

    public function findByEmail(string $email): ?UserEntity
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        /** @var UserEntity|null $user */
        $user = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.email = :email')
            ->setParameter('email', $normalized)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    public function findByFacilityId(FacilityId $facilityId): array
    {
        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('u.displayName', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findAllOrdered(): array
    {
        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->orderBy('u.displayName', 'ASC')
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function save(UserEntity $user): void
    {
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }
}
