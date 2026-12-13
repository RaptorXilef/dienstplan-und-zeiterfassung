<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\SharedKernel\Domain\CarrierId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineCarrierRepository implements CarrierRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(CarrierId $id): ?CarrierEntity
    {
        return $this->entityManager->find(CarrierEntity::class, $id->toString());
    }

    public function findAllOrdered(): array
    {
        /** @var list<CarrierEntity> $carriers */
        $carriers = $this->entityManager
            ->createQueryBuilder()
            ->select('c')
            ->from(CarrierEntity::class, 'c')
            ->orderBy('c.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $carriers;
    }

    public function save(CarrierEntity $carrier): void
    {
        $this->entityManager->persist($carrier);
        $this->entityManager->flush();
    }
}
