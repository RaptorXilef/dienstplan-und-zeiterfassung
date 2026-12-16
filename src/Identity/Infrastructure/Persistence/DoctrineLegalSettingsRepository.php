<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Identity\Application\Port\LegalSettingsRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\LegalSettingsEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineLegalSettingsRepository implements LegalSettingsRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function get(): LegalSettingsEntity
    {
        try {
            $existing = $this->entityManager->find(
                LegalSettingsEntity::class,
                LegalSettingsEntity::SINGLETON_ID,
            );

            return $existing ?? new LegalSettingsEntity();
        } catch (\Throwable) {
            return new LegalSettingsEntity();
        }
    }

    public function save(LegalSettingsEntity $settings): void
    {
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
    }
}
