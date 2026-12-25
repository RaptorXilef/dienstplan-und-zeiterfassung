<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;

interface SecurityAuditLogRepositoryInterface
{
    public function save(SecurityAuditLogEntity $entry): void;

    /**
     * @param list<string>|null $actionFilters
     *
     * @return list<SecurityAuditLogEntity>
     */
    public function findLatest(int $limit = 200, ?string $actionFilter = null, ?array $actionFilters = null): array;
}
