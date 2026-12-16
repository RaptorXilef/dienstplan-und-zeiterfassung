<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\KioskDeviceEnrollmentEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineKioskDeviceEnrollmentRepository implements KioskDeviceEnrollmentRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findActiveFacilityIdsForDevice(
        string $deviceTokenHash,
        \DateTimeImmutable $now,
    ): array {
        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));

        /** @var list<array{facilityId: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT e.facilityId AS facilityId')
            ->from(KioskDeviceEnrollmentEntity::class, 'e')
            ->where('e.deviceTokenHash = :deviceTokenHash')
            ->andWhere('e.expiresAt IS NULL OR e.expiresAt > :now')
            ->setParameter('deviceTokenHash', $deviceTokenHash)
            ->setParameter('now', $nowUtc)
            ->orderBy('e.facilityId', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $facilityIds = [];
        foreach ($rows as $row) {
            $facilityIds[] = FacilityId::fromString($row['facilityId']);
        }

        return $facilityIds;
    }

    public function findActiveForDeviceAndFacility(
        string $deviceTokenHash,
        FacilityId $facilityId,
        \DateTimeImmutable $now,
    ): array {
        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));

        /** @var list<KioskDeviceEnrollmentEntity> $enrollments */
        $enrollments = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(KioskDeviceEnrollmentEntity::class, 'e')
            ->where('e.deviceTokenHash = :deviceTokenHash')
            ->andWhere('e.facilityId = :facilityId')
            ->andWhere('e.expiresAt IS NULL OR e.expiresAt > :now')
            ->setParameter('deviceTokenHash', $deviceTokenHash)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('now', $nowUtc)
            ->orderBy('e.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $enrollments;
    }

    public function findOne(
        string $deviceTokenHash,
        FacilityId $facilityId,
        UserId $userId,
    ): ?KioskDeviceEnrollmentEntity {
        $enrollment = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(KioskDeviceEnrollmentEntity::class, 'e')
            ->where('e.deviceTokenHash = :deviceTokenHash')
            ->andWhere('e.facilityId = :facilityId')
            ->andWhere('e.userId = :userId')
            ->setParameter('deviceTokenHash', $deviceTokenHash)
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('userId', $userId->toString())
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $enrollment instanceof KioskDeviceEnrollmentEntity ? $enrollment : null;
    }

    public function countByUserId(UserId $userId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(KioskDeviceEnrollmentEntity::class, 'e')
            ->where('e.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function save(KioskDeviceEnrollmentEntity $enrollment): void
    {
        $this->entityManager->persist($enrollment);
        $this->entityManager->flush();
    }

    public function delete(KioskDeviceEnrollmentEntity $enrollment): void
    {
        $this->entityManager->remove($enrollment);
        $this->entityManager->flush();
    }

    public function deleteAllForUser(UserId $userId): int
    {
        $deleted = $this->entityManager->createQueryBuilder()
            ->delete(KioskDeviceEnrollmentEntity::class, 'e')
            ->where('e.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->execute();

        return is_int($deleted) ? $deleted : 0;
    }

    public function deleteExpired(\DateTimeImmutable $now): int
    {
        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));

        $deleted = $this->entityManager->createQueryBuilder()
            ->delete(KioskDeviceEnrollmentEntity::class, 'e')
            ->where('e.expiresAt IS NOT NULL')
            ->andWhere('e.expiresAt <= :now')
            ->setParameter('now', $nowUtc)
            ->getQuery()
            ->execute();

        return is_int($deleted) ? $deleted : 0;
    }
}
