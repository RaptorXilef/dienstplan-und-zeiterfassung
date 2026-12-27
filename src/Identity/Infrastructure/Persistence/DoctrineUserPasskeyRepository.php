<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineUserPasskeyRepository implements UserPasskeyRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?UserPasskeyEntity
    {
        return $this->entityManager->find(UserPasskeyEntity::class, $id);
    }

    public function findByUserId(UserId $userId): array
    {
        /** @var list<UserPasskeyEntity> $items */
        $items = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(UserPasskeyEntity::class, 'p')
            ->where('p.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->orderBy('p.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $items;
    }

    public function countByUserId(UserId $userId): int
    {
        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(UserPasskeyEntity::class, 'p')
            ->where('p.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    public function findByCredentialIdHash(string $credentialIdHash): ?UserPasskeyEntity
    {
        /** @var UserPasskeyEntity|null $item */
        $item = $this->entityManager->getRepository(UserPasskeyEntity::class)
            ->findOneBy(['credentialIdHash' => $credentialIdHash]);

        return $item;
    }

    public function save(UserPasskeyEntity $passkey): void
    {
        $this->entityManager->persist($passkey);
        $this->entityManager->flush();
    }

    public function delete(UserPasskeyEntity $passkey): void
    {
        $this->entityManager->remove($passkey);
        $this->entityManager->flush();
    }

    public function deleteAllForUser(UserId $userId): int
    {
        $deleted = $this->entityManager->createQueryBuilder()
            ->delete(UserPasskeyEntity::class, 'p')
            ->where('p.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->execute();

        return is_int($deleted) ? $deleted : 0;
    }
}
