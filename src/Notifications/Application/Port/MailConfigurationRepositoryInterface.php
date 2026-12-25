<?php

declare(strict_types=1);

namespace App\Notifications\Application\Port;

use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface MailConfigurationRepositoryInterface
{
    public function findById(string $id): ?MailConfigurationEntity;

    public function findGlobalFallback(): ?MailConfigurationEntity;

    public function findByCarrierId(CarrierId $carrierId): ?MailConfigurationEntity;

    public function findByFacilityId(FacilityId $facilityId): ?MailConfigurationEntity;

    public function findByScopeKey(string $scopeKey): ?MailConfigurationEntity;

    /**
     * @return list<MailConfigurationEntity>
     */
    public function findAllActive(): array;

    /**
     * @return list<MailConfigurationEntity>
     */
    public function findAllActiveForGlobalCron(): array;

    /**
     * @return list<MailConfigurationEntity>
     */
    public function findAllWithEncryptedSecrets(): array;

    public function save(MailConfigurationEntity $configuration): void;

    public function delete(MailConfigurationEntity $configuration): void;
}
