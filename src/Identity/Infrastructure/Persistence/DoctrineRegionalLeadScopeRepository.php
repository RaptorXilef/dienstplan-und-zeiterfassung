<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserRegionalFacilityEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineRegionalLeadScopeRepository implements RegionalLeadScopeLookupInterface, RegionalLeadScopeManagerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function findAssignedFacilityIds(UserId $userId): array
    {
        /** @var list<UserRegionalFacilityEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('r')
            ->from(UserRegionalFacilityEntity::class, 'r')
            ->where('r.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->orderBy('r.createdAt', \SortDirection::Ascending)
            ->addOrderBy('r.facilityId', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (UserRegionalFacilityEntity $row): FacilityId => $row->getFacilityId(),
            $rows,
        );
    }

    public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
    {
        $row = $this->entityManager->find(UserRegionalFacilityEntity::class, [
            'userId' => $userId->toString(),
            'facilityId' => $facilityId->toString(),
        ]);

        return $row instanceof UserRegionalFacilityEntity;
    }

    public function findAssignedFacilityIdsByUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (UserId $id): string => $id->toString(),
            $userIds,
        )));

        /** @var list<UserRegionalFacilityEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('r')
            ->from(UserRegionalFacilityEntity::class, 'r')
            ->where('r.userId IN (:userIds)')
            ->setParameter('userIds', $idStrings)
            ->orderBy('r.createdAt', \SortDirection::Ascending)
            ->addOrderBy('r.facilityId', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $grouped = [];
        foreach ($idStrings as $userIdString) {
            $grouped[$userIdString] = [];
        }

        foreach ($rows as $row) {
            $grouped[$row->getUserIdString()][] = $row->getFacilityId();
        }

        return $grouped;
    }

    public function replaceAssignedFacilities(UserId $userId, array $facilityIds): void
    {
        /** @var array<string, FacilityId> $desired */
        $desired = [];
        foreach ($facilityIds as $facilityId) {
            $desired[$facilityId->toString()] = $facilityId;
        }

        /** @var list<UserRegionalFacilityEntity> $existingRows */
        $existingRows = $this->entityManager
            ->createQueryBuilder()
            ->select('r')
            ->from(UserRegionalFacilityEntity::class, 'r')
            ->where('r.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->getResult();

        /** @var array<string, true> $existingMap */
        $existingMap = [];
        $changed = false;

        foreach ($existingRows as $row) {
            $facIdString = $row->getFacilityIdString();
            if (!isset($desired[$facIdString])) {
                $this->entityManager->remove($row);
                $changed = true;
            } else {
                $existingMap[$facIdString] = true;
            }
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ($desired as $facIdString => $facilityId) {
            if (!isset($existingMap[$facIdString])) {
                $this->entityManager->persist(new UserRegionalFacilityEntity($userId, $facilityId, $now));
                $changed = true;
            }
        }

        if ($changed) {
            $this->entityManager->flush();
        }
    }

    public function assignFacility(UserId $userId, FacilityId $facilityId): void
    {
        if ($this->isFacilityAssigned($userId, $facilityId)) {
            return;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->entityManager->persist(new UserRegionalFacilityEntity($userId, $facilityId, $now));
        $this->entityManager->flush();
    }

    public function clearAssignedFacilities(UserId $userId): int
    {
        /** @var list<UserRegionalFacilityEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('r')
            ->from(UserRegionalFacilityEntity::class, 'r')
            ->where('r.userId = :userId')
            ->setParameter('userId', $userId->toString())
            ->getQuery()
            ->getResult();

        if ($rows === []) {
            return 0;
        }

        foreach ($rows as $row) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();

        return count($rows);
    }
}
