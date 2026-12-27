<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\SharedKernel\Domain\CarrierId;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrineCarrierRepository implements CarrierRepositoryInterface, ResetInterface
{
    private ?int $cachedRequestObjectId = null;

    /** @var list<CarrierEntity>|null */
    private ?array $allOrdered = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function findById(CarrierId $id): ?CarrierEntity
    {
        return $this->entityManager->find(CarrierEntity::class, $id->toString());
    }

    public function findByShortCode(string $shortCode): ?CarrierEntity
    {
        $normalized = strtolower(trim($shortCode));
        if ($normalized === '') {
            return null;
        }

        /** @var CarrierEntity|null $carrier */
        $carrier = $this->entityManager
            ->createQueryBuilder()
            ->select('c')
            ->from(CarrierEntity::class, 'c')
            ->where('c.shortCode = :shortCode')
            ->setParameter('shortCode', $normalized)
            ->getQuery()
            ->getOneOrNullResult();

        return $carrier;
    }

    public function findAllOrdered(): array
    {
        $cacheActive = $this->isRequestCacheActive();
        if ($cacheActive && $this->allOrdered !== null) {
            return $this->allOrdered;
        }

        /** @var list<CarrierEntity> $carriers */
        $carriers = $this->entityManager
            ->createQueryBuilder()
            ->select('c')
            ->from(CarrierEntity::class, 'c')
            ->orderBy('c.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        if ($cacheActive) {
            $this->allOrdered = $carriers;
        }

        return $carriers;
    }

    public function save(CarrierEntity $carrier): void
    {
        $this->entityManager->persist($carrier);
        $this->entityManager->flush();
        $this->reset();
    }

    public function reset(): void
    {
        $this->cachedRequestObjectId = null;
        $this->allOrdered = null;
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
