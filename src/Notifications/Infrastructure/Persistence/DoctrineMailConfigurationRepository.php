<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence;

use App\Contracts\Notifications\MailScopeType;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineMailConfigurationRepository implements MailConfigurationRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?MailConfigurationEntity
    {
        /** @var MailConfigurationEntity|null $entity */
        $entity = $this->entityManager->find(MailConfigurationEntity::class, $id);

        return $entity;
    }

    public function findGlobalFallback(): ?MailConfigurationEntity
    {
        return $this->findByScopeKey(MailScopeType::buildScopeKey(MailScopeType::GlobalFallback));
    }

    public function findByCarrierId(CarrierId $carrierId): ?MailConfigurationEntity
    {
        return $this->findByScopeKey(MailScopeType::buildScopeKey(MailScopeType::Carrier, $carrierId->toString()));
    }

    public function findByFacilityId(FacilityId $facilityId): ?MailConfigurationEntity
    {
        return $this->findByScopeKey(MailScopeType::buildScopeKey(MailScopeType::Facility, $facilityId->toString()));
    }

    public function findByScopeKey(string $scopeKey): ?MailConfigurationEntity
    {
        /** @var MailConfigurationEntity|null $entity */
        $entity = $this->entityManager
            ->getRepository(MailConfigurationEntity::class)
            ->findOneBy(['scopeKey' => $scopeKey]);

        return $entity;
    }

    public function findAllActive(): array
    {
        /** @var list<MailConfigurationEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('mc')
            ->from(MailConfigurationEntity::class, 'mc')
            ->where('mc.isActive = :active')
            ->setParameter('active', true)
            ->orderBy('mc.scopeKey', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    public function findAllActiveForGlobalCron(): array
    {
        /** @var list<MailConfigurationEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('mc')
            ->from(MailConfigurationEntity::class, 'mc')
            ->where('mc.isActive = :active')
            ->andWhere('mc.customCronEnabled = :customCron')
            ->setParameter('active', true)
            ->setParameter('customCron', false)
            ->orderBy('mc.scopeKey', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    public function findAllWithEncryptedSecrets(): array
    {
        /** @var list<MailConfigurationEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('mc')
            ->from(MailConfigurationEntity::class, 'mc')
            ->where('mc.encryptedSecretsJson IS NOT NULL')
            ->orderBy('mc.scopeKey', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $entities;
    }

    public function save(MailConfigurationEntity $configuration): void
    {
        $this->entityManager->persist($configuration);
        $this->entityManager->flush();
    }

    public function delete(MailConfigurationEntity $configuration): void
    {
        $this->entityManager->remove($configuration);
        $this->entityManager->flush();
    }
}
