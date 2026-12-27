<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineScheduleCodeTemplateRepository implements ScheduleCodeTemplateRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?ScheduleCodeTemplateEntity
    {
        return $this->entityManager->find(ScheduleCodeTemplateEntity::class, $id);
    }

    public function findByCarrierId(CarrierId $carrierId): array
    {
        /** @var list<ScheduleCodeTemplateEntity> $results */
        $results = $this->entityManager->getRepository(ScheduleCodeTemplateEntity::class)->findBy(
            ['carrierId' => $carrierId->toString()],
            ['sortOrder' => 'ASC', 'code' => 'ASC'],
        );

        return $results;
    }

    public function findByFacilityId(FacilityId $facilityId): array
    {
        /** @var list<ScheduleCodeTemplateEntity> $results */
        $results = $this->entityManager->getRepository(ScheduleCodeTemplateEntity::class)->findBy(
            ['facilityId' => $facilityId->toString()],
            ['sortOrder' => 'ASC', 'code' => 'ASC'],
        );

        return $results;
    }

    public function findByCarrierIds(array $carrierIds): array
    {
        if ($carrierIds === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (CarrierId $id): string => $id->toString(),
            $carrierIds,
        )));

        /** @var list<ScheduleCodeTemplateEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(ScheduleCodeTemplateEntity::class, 't')
            ->where('t.carrierId IN (:carrierIds)')
            ->setParameter('carrierIds', $idStrings)
            ->orderBy('t.sortOrder', \SortDirection::Ascending)
            ->addOrderBy('t.code', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $grouped = [];
        foreach ($idStrings as $carrierIdString) {
            $grouped[$carrierIdString] = [];
        }
        foreach ($rows as $row) {
            $cid = $row->getCarrierIdString();
            if ($cid !== null) {
                $grouped[$cid][] = $row;
            }
        }

        return $grouped;
    }

    public function findByFacilityIds(array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $idStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $facilityIds,
        )));

        /** @var list<ScheduleCodeTemplateEntity> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(ScheduleCodeTemplateEntity::class, 't')
            ->where('t.facilityId IN (:facilityIds)')
            ->setParameter('facilityIds', $idStrings)
            ->orderBy('t.sortOrder', \SortDirection::Ascending)
            ->addOrderBy('t.code', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $grouped = [];
        foreach ($idStrings as $facilityIdString) {
            $grouped[$facilityIdString] = [];
        }
        foreach ($rows as $row) {
            $fid = $row->getFacilityIdString();
            if ($fid !== null) {
                $grouped[$fid][] = $row;
            }
        }

        return $grouped;
    }

    public function save(ScheduleCodeTemplateEntity $template): void
    {
        $this->entityManager->persist($template);
        $this->entityManager->flush();
    }

    public function remove(ScheduleCodeTemplateEntity $template): void
    {
        $this->entityManager->remove($template);
        $this->entityManager->flush();
    }
}
