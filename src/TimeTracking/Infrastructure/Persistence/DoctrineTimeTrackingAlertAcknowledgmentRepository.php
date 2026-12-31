<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use App\TimeTracking\Application\Port\TimeTrackingAlertAcknowledgmentRepositoryInterface;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeTrackingAlertAcknowledgmentEntity;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class DoctrineTimeTrackingAlertAcknowledgmentRepository implements TimeTrackingAlertAcknowledgmentRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Autowire(service: 'doctrine')]
        private ?Registry $managerRegistry = null,
    ) {
    }

    private function em(): EntityManagerInterface
    {
        if ($this->managerRegistry !== null) {
            $manager = $this->managerRegistry->getManager();
            if ($manager instanceof EntityManagerInterface) {
                return $manager;
            }
        }

        return $this->entityManager;
    }

    /**
     * @return array<string, TimeTrackingAlertAcknowledgmentEntity>
     */
    public function findAcknowledgedByFacility(FacilityId $facilityId): array
    {
        /** @var list<TimeTrackingAlertAcknowledgmentEntity> $rows */
        $rows = $this->em()
            ->createQueryBuilder()
            ->select('a')
            ->from(TimeTrackingAlertAcknowledgmentEntity::class, 'a')
            ->where('a.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->getQuery()
            ->getResult();

        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row->getAlertKey()] = $row;
        }

        return $byKey;
    }

    public function acknowledge(
        FacilityId $facilityId,
        string $alertKey,
        UserId $actorUserId,
        \DateTimeImmutable $nowUtc,
    ): void {
        $em = $this->em();
        $existing = $em->getRepository(TimeTrackingAlertAcknowledgmentEntity::class)->findOneBy([
            'facilityId' => $facilityId->toString(),
            'alertKey' => $alertKey,
        ]);
        if ($existing instanceof TimeTrackingAlertAcknowledgmentEntity) {
            return;
        }

        $entity = new TimeTrackingAlertAcknowledgmentEntity(
            facilityId: $facilityId,
            alertKey: $alertKey,
            acknowledgedByUserId: $actorUserId,
            acknowledgedAtUtc: $nowUtc,
        );

        try {
            $em->persist($entity);
            $em->flush();
        } catch (UniqueConstraintViolationException) {
            // Idempotent concurrent acknowledgment.
        }
    }

    public function reopen(FacilityId $facilityId, string $alertKey): void
    {
        $this->em()
            ->createQueryBuilder()
            ->delete(TimeTrackingAlertAcknowledgmentEntity::class, 'a')
            ->where('a.facilityId = :facilityId')
            ->andWhere('a.alertKey = :alertKey')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('alertKey', $alertKey)
            ->getQuery()
            ->execute();
    }
}
