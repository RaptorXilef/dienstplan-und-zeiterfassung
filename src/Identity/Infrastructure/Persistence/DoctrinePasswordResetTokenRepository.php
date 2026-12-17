<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\PasswordResetTokenEntity;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrinePasswordResetTokenRepository implements PasswordResetTokenRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findValidByTokenHash(string $tokenHash, \DateTimeImmutable $now): ?PasswordResetTokenEntity
    {
        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));

        /** @var PasswordResetTokenEntity|null $token */
        $token = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(PasswordResetTokenEntity::class, 't')
            ->where('t.tokenHash = :tokenHash')
            ->andWhere('t.usedAt IS NULL')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('tokenHash', strtolower(trim($tokenHash)))
            ->setParameter('now', $nowUtc)
            ->getQuery()
            ->getOneOrNullResult();

        return $token;
    }

    public function invalidateOpenTokensForUser(UserId $userId, \DateTimeImmutable $usedAt): void
    {
        $usedAtUtc = $usedAt->setTimezone(new \DateTimeZone('UTC'));

        $this->entityManager
            ->createQueryBuilder()
            ->update(PasswordResetTokenEntity::class, 't')
            ->set('t.usedAt', ':usedAt')
            ->where('t.userId = :userId')
            ->andWhere('t.usedAt IS NULL')
            ->setParameter('usedAt', $usedAtUtc)
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->execute();
    }

    public function save(PasswordResetTokenEntity $token): void
    {
        $this->entityManager->persist($token);
        $this->entityManager->flush();
    }

    public function deleteAllForUser(UserId $userId): int
    {
        /** @var int $deleted */
        $deleted = $this->entityManager
            ->createQueryBuilder()
            ->delete(PasswordResetTokenEntity::class, 't')
            ->where('t.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->execute();

        return $deleted;
    }

    public function deleteExpired(\DateTimeImmutable $before): int
    {
        $beforeUtc = $before->setTimezone(new \DateTimeZone('UTC'));

        /** @var int $deleted */
        $deleted = $this->entityManager
            ->createQueryBuilder()
            ->delete(PasswordResetTokenEntity::class, 't')
            ->where('t.expiresAt <= :before')
            ->setParameter('before', $beforeUtc)
            ->getQuery()
            ->execute();

        return $deleted;
    }
}
