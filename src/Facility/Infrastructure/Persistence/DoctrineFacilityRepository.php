<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineFacilityRepository implements FacilityRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(FacilityId $id): ?FacilityEntity
    {
        return $this->entityManager->find(FacilityEntity::class, $id->toString());
    }

    public function findByKioskCode(string $kioskCode): ?FacilityEntity
    {
        $normalized = FacilityEntity::normalizeKioskCode($kioskCode);
        if ($normalized === null) {
            return null;
        }

        $facility = $this->entityManager
            ->createQueryBuilder()
            ->select('f')
            ->from(FacilityEntity::class, 'f')
            ->where('f.kioskCode = :kioskCode')
            ->setParameter('kioskCode', $normalized)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $facility instanceof FacilityEntity ? $facility : null;
    }

    public function findAllOrdered(): array
    {
        /** @var list<FacilityEntity> $facilities */
        $facilities = $this->entityManager
            ->createQueryBuilder()
            ->select('f', 'a')
            ->from(FacilityEntity::class, 'f')
            ->leftJoin('f.areas', 'a')
            ->orderBy('f.name', \SortDirection::Ascending)
            ->addOrderBy('a.sortOrder', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $facilities;
    }

    public function findByCarrierId(CarrierId $carrierId): array
    {
        /** @var list<FacilityEntity> $facilities */
        $facilities = $this->entityManager
            ->createQueryBuilder()
            ->select('f', 'a')
            ->from(FacilityEntity::class, 'f')
            ->leftJoin('f.areas', 'a')
            ->where('f.carrierId = :carrierId')
            ->setParameter('carrierId', $carrierId->toString())
            ->orderBy('f.name', \SortDirection::Ascending)
            ->addOrderBy('a.sortOrder', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $facilities;
    }

    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $ids,
        )));

        /** @var list<FacilityEntity> $facilities */
        $facilities = $this->entityManager
            ->createQueryBuilder()
            ->select('f', 'a')
            ->from(FacilityEntity::class, 'f')
            ->leftJoin('f.areas', 'a')
            ->where('f.id IN (:ids)')
            ->setParameter('ids', $idStrings)
            ->orderBy('f.name', \SortDirection::Ascending)
            ->addOrderBy('a.sortOrder', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $facilities;
    }

    public function save(FacilityEntity $facility): void
    {
        $this->entityManager->persist($facility);
        $this->entityManager->flush();
    }
}
