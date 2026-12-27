<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence;

use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Persistence\Entity\OvertimeCreditEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineOvertimeCreditRepository implements OvertimeCreditRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findByFacility(
        FacilityId $facilityId,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
        ?StaffId $staffId = null,
    ): array {
        $utc = new \DateTimeZone('UTC');
        $qb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(OvertimeCreditEntity::class, 'c')
            ->where('c.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('c.creditDate', \SortDirection::Descending)
            ->addOrderBy('c.grantedAt', \SortDirection::Descending);

        if ($fromDateIso !== null && OvertimeCreditRecord::isValidIsoDate($fromDateIso)) {
            $qb->andWhere('c.creditDate >= :fromDate')
                ->setParameter('fromDate', new \DateTimeImmutable($fromDateIso.' 00:00:00', $utc));
        }

        if ($toDateIso !== null && OvertimeCreditRecord::isValidIsoDate($toDateIso)) {
            $qb->andWhere('c.creditDate <= :toDate')
                ->setParameter('toDate', new \DateTimeImmutable($toDateIso.' 00:00:00', $utc));
        }

        if ($staffId !== null) {
            $qb->andWhere('c.staffId = :staffId')
                ->setParameter('staffId', $staffId->toString());
        }

        /** @var list<OvertimeCreditEntity> $entities */
        $entities = $qb->getQuery()->getResult();

        return array_map(
            static fn (OvertimeCreditEntity $entity): OvertimeCreditRecord => $entity->toRecord(),
            $entities,
        );
    }

    public function findById(FacilityId $facilityId, string $creditId): ?OvertimeCreditRecord
    {
        /** @var ?OvertimeCreditEntity $entity */
        $entity = $this->entityManager->getRepository(OvertimeCreditEntity::class)->findOneBy([
            'id' => $creditId,
            'facilityId' => $facilityId->toString(),
        ]);

        return $entity?->toRecord();
    }

    public function save(OvertimeCreditRecord $record): void
    {
        /** @var ?OvertimeCreditEntity $existing */
        $existing = $this->entityManager->getRepository(OvertimeCreditEntity::class)->findOneBy([
            'id' => $record->id,
            'facilityId' => $record->facilityId,
        ]);

        if ($existing !== null) {
            $existing->applyRevocationFromRecord($record);
        } else {
            $this->entityManager->persist(new OvertimeCreditEntity($record));
        }

        $this->entityManager->flush();
    }
}
