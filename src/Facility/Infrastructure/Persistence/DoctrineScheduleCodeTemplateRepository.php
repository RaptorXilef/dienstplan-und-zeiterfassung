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
