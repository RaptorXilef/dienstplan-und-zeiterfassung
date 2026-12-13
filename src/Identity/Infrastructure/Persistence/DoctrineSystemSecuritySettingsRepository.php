<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\SystemSecuritySettingsRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\SystemSecuritySettingsEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineSystemSecuritySettingsRepository implements SystemSecuritySettingsRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function get(): SystemSecuritySettingsEntity
    {
        $existing = $this->entityManager->find(
            SystemSecuritySettingsEntity::class,
            SystemSecuritySettingsEntity::SINGLETON_ID,
        );

        return $existing ?? new SystemSecuritySettingsEntity();
    }

    public function save(SystemSecuritySettingsEntity $settings): void
    {
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
    }
}
