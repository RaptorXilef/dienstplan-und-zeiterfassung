<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityType;
use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityTypeEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineFacilityTypeRepository implements FacilityTypeRepositoryInterface
{
    private const array DEFAULT_TYPES = [
        [
            'id' => '019b1000-0000-7000-8000-000000000001',
            'code' => 'kita',
            'name' => 'Kindertagesstaette',
            'sortOrder' => 1,
            'isDefault' => true,
        ],
        [
            'id' => '019b1000-0000-7000-8000-000000000002',
            'code' => 'hort',
            'name' => 'Hort',
            'sortOrder' => 2,
            'isDefault' => false,
        ],
        [
            'id' => '019b1000-0000-7000-8000-000000000003',
            'code' => 'schule',
            'name' => 'Schule',
            'sortOrder' => 3,
            'isDefault' => false,
        ],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?FacilityTypeEntity
    {
        return $this->entityManager->find(FacilityTypeEntity::class, $id);
    }

    public function findByCode(string $code): ?FacilityTypeEntity
    {
        $this->ensureDefaultsSeeded();

        $normalized = FacilityType::normalizeCode($code);
        if ($normalized === '') {
            return null;
        }

        /** @var FacilityTypeEntity|null $entity */
        $entity = $this->entityManager
            ->createQueryBuilder()
            ->select('ft')
            ->from(FacilityTypeEntity::class, 'ft')
            ->where('ft.code = :code')
            ->setParameter('code', $normalized)
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    public function findDefault(): ?FacilityTypeEntity
    {
        $this->ensureDefaultsSeeded();

        /** @var FacilityTypeEntity|null $entity */
        $entity = $this->entityManager
            ->createQueryBuilder()
            ->select('ft')
            ->from(FacilityTypeEntity::class, 'ft')
            ->where('ft.isDefault = :isDefault')
            ->setParameter('isDefault', true)
            ->orderBy('ft.sortOrder', \SortDirection::Ascending)
            ->addOrderBy('ft.name', \SortDirection::Ascending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if ($entity !== null) {
            return $entity;
        }

        $all = $this->findAllOrdered();

        return $all[0] ?? null;
    }

    public function findAllOrdered(): array
    {
        $this->ensureDefaultsSeeded();

        /** @var list<FacilityTypeEntity> $types */
        $types = $this->entityManager
            ->createQueryBuilder()
            ->select('ft')
            ->from(FacilityTypeEntity::class, 'ft')
            ->orderBy('ft.sortOrder', \SortDirection::Ascending)
            ->addOrderBy('ft.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $types;
    }

    public function countAssignedFacilitiesByCode(): array
    {
        /** @var list<array{type: string, facilityCount: int|string}> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('f.type AS type, COUNT(f.id) AS facilityCount')
            ->from(FacilityEntity::class, 'f')
            ->groupBy('f.type')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['type']] = (int) $row['facilityCount'];
        }

        return $counts;
    }

    public function save(FacilityTypeEntity $facilityType): void
    {
        $this->entityManager->persist($facilityType);
        $this->entityManager->flush();
    }

    public function setAsDefault(FacilityTypeEntity $target): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->entityManager->wrapInTransaction(function () use ($target, $now): void {
            /** @var list<FacilityTypeEntity> $all */
            $all = $this->entityManager
                ->createQueryBuilder()
                ->select('ft')
                ->from(FacilityTypeEntity::class, 'ft')
                ->getQuery()
                ->getResult();

            foreach ($all as $item) {
                $shouldBeDefault = $item->getId() === $target->getId();
                if ($item->isDefault() !== $shouldBeDefault) {
                    $item->markAsDefault($shouldBeDefault, $now);
                }
            }

            if (!$target->isDefault()) {
                $target->markAsDefault(true, $now);
            }

            $this->entityManager->flush();
        });
    }

    public function deleteAndReassignFacilities(FacilityTypeEntity $typeToDelete, FacilityTypeEntity $fallbackType): int
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $reassignedCount = 0;

        $this->entityManager->wrapInTransaction(function () use ($typeToDelete, $fallbackType, $now, &$reassignedCount): void {
            /** @var list<FacilityEntity> $affectedFacilities */
            $affectedFacilities = $this->entityManager
                ->createQueryBuilder()
                ->select('f')
                ->from(FacilityEntity::class, 'f')
                ->where('f.type = :oldCode')
                ->setParameter('oldCode', $typeToDelete->getCode())
                ->getQuery()
                ->getResult();

            foreach ($affectedFacilities as $facility) {
                $facility->changeType($fallbackType->getCode(), $now);
                ++$reassignedCount;
            }

            $this->entityManager->remove($typeToDelete);
            $this->entityManager->flush();
        });

        return $reassignedCount;
    }

    public function ensureDefaultsSeeded(): void
    {
        $count = (int) $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(ft.id)')
            ->from(FacilityTypeEntity::class, 'ft')
            ->getQuery()
            ->getSingleScalarResult();

        if ($count > 0) {
            return;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach (self::DEFAULT_TYPES as $seed) {
            $entity = new FacilityTypeEntity(
                id: $seed['id'],
                code: $seed['code'],
                name: $seed['name'],
                sortOrder: $seed['sortOrder'],
                isDefault: $seed['isDefault'],
                now: $now,
            );
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();
    }
}
