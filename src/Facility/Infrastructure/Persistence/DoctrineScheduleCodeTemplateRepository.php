<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrineScheduleCodeTemplateRepository implements ScheduleCodeTemplateRepositoryInterface, ResetInterface
{
    private ?int $cachedRequestObjectId = null;

    /** @var array<string, list<ScheduleCodeTemplateEntity>> */
    private array $byCarrierId = [];

    /** @var array<string, list<ScheduleCodeTemplateEntity>> */
    private array $byFacilityId = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function findById(string $id): ?ScheduleCodeTemplateEntity
    {
        return $this->entityManager->find(ScheduleCodeTemplateEntity::class, $id);
    }

    public function findByCarrierId(CarrierId $carrierId): array
    {
        $cacheActive = $this->isRequestCacheActive();
        $key = $carrierId->toString();
        if ($cacheActive && array_key_exists($key, $this->byCarrierId)) {
            return $this->byCarrierId[$key];
        }

        /** @var list<ScheduleCodeTemplateEntity> $results */
        $results = $this->entityManager->getRepository(ScheduleCodeTemplateEntity::class)->findBy(
            ['carrierId' => $key],
            ['sortOrder' => 'ASC', 'code' => 'ASC'],
        );

        if ($cacheActive) {
            $this->byCarrierId[$key] = $results;
        }

        return $results;
    }

    public function findByFacilityId(FacilityId $facilityId): array
    {
        $cacheActive = $this->isRequestCacheActive();
        $key = $facilityId->toString();
        if ($cacheActive && array_key_exists($key, $this->byFacilityId)) {
            return $this->byFacilityId[$key];
        }

        /** @var list<ScheduleCodeTemplateEntity> $results */
        $results = $this->entityManager->getRepository(ScheduleCodeTemplateEntity::class)->findBy(
            ['facilityId' => $key],
            ['sortOrder' => 'ASC', 'code' => 'ASC'],
        );

        if ($cacheActive) {
            $this->byFacilityId[$key] = $results;
        }

        return $results;
    }

    public function findByCarrierIds(array $carrierIds): array
    {
        if ($carrierIds === []) {
            return [];
        }

        $cacheActive = $this->isRequestCacheActive();
        $idStrings = array_values(array_unique(array_map(
            static fn (CarrierId $id): string => $id->toString(),
            $carrierIds,
        )));

        $missingIds = $cacheActive
            ? array_values(array_filter(
                $idStrings,
                fn (string $id): bool => !array_key_exists($id, $this->byCarrierId),
            ))
            : $idStrings;

        $fetched = [];
        if ($missingIds !== []) {
            /** @var list<ScheduleCodeTemplateEntity> $rows */
            $rows = $this->entityManager
                ->createQueryBuilder()
                ->select('t')
                ->from(ScheduleCodeTemplateEntity::class, 't')
                ->where('t.carrierId IN (:carrierIds)')
                ->setParameter('carrierIds', $missingIds)
                ->orderBy('t.sortOrder', \SortDirection::Ascending)
                ->addOrderBy('t.code', \SortDirection::Ascending)
                ->getQuery()
                ->getResult();

            foreach ($missingIds as $missingId) {
                $fetched[$missingId] = [];
            }
            foreach ($rows as $row) {
                $cid = $row->getCarrierIdString();
                if ($cid !== null) {
                    $fetched[$cid][] = $row;
                }
            }

            if ($cacheActive) {
                foreach ($fetched as $cid => $entities) {
                    $this->byCarrierId[$cid] = $entities;
                }
            }
        }

        $grouped = [];
        foreach ($idStrings as $carrierIdString) {
            $grouped[$carrierIdString] = $cacheActive
                ? ($this->byCarrierId[$carrierIdString] ?? [])
                : ($fetched[$carrierIdString] ?? []);
        }

        return $grouped;
    }

    public function findByFacilityIds(array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $cacheActive = $this->isRequestCacheActive();
        $idStrings = array_values(array_unique(array_map(
            static fn (FacilityId $id): string => $id->toString(),
            $facilityIds,
        )));

        $missingIds = $cacheActive
            ? array_values(array_filter(
                $idStrings,
                fn (string $id): bool => !array_key_exists($id, $this->byFacilityId),
            ))
            : $idStrings;

        $fetched = [];
        if ($missingIds !== []) {
            /** @var list<ScheduleCodeTemplateEntity> $rows */
            $rows = $this->entityManager
                ->createQueryBuilder()
                ->select('t')
                ->from(ScheduleCodeTemplateEntity::class, 't')
                ->where('t.facilityId IN (:facilityIds)')
                ->setParameter('facilityIds', $missingIds)
                ->orderBy('t.sortOrder', \SortDirection::Ascending)
                ->addOrderBy('t.code', \SortDirection::Ascending)
                ->getQuery()
                ->getResult();

            foreach ($missingIds as $missingId) {
                $fetched[$missingId] = [];
            }
            foreach ($rows as $row) {
                $fid = $row->getFacilityIdString();
                if ($fid !== null) {
                    $fetched[$fid][] = $row;
                }
            }

            if ($cacheActive) {
                foreach ($fetched as $fid => $entities) {
                    $this->byFacilityId[$fid] = $entities;
                }
            }
        }

        $grouped = [];
        foreach ($idStrings as $facilityIdString) {
            $grouped[$facilityIdString] = $cacheActive
                ? ($this->byFacilityId[$facilityIdString] ?? [])
                : ($fetched[$facilityIdString] ?? []);
        }

        return $grouped;
    }

    public function save(ScheduleCodeTemplateEntity $template): void
    {
        $this->entityManager->persist($template);
        $this->entityManager->flush();
        $this->reset();
    }

    public function remove(ScheduleCodeTemplateEntity $template): void
    {
        $this->entityManager->remove($template);
        $this->entityManager->flush();
        $this->reset();
    }

    public function reset(): void
    {
        $this->cachedRequestObjectId = null;
        $this->byCarrierId = [];
        $this->byFacilityId = [];
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    private function isRequestCacheActive(): bool
    {
        if ($this->requestStack === null) {
            return true;
        }

        $request = $this->requestStack->getCurrentRequest();
        $requestObjectId = $request !== null ? spl_object_id($request) : null;
        if ($requestObjectId !== $this->cachedRequestObjectId) {
            $this->reset();
            $this->cachedRequestObjectId = $requestObjectId;
        }

        return $requestObjectId !== null;
    }
}
