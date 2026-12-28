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
    public function findLatest(
        int $limit = 200,
        ?string $actionFilter = null,
        ?array $actionFilters = null,
        ?string $search = null,
        ?\DateTimeImmutable $from = null,
        ?\DateTimeImmutable $to = null,
        int $offset = 0,
    ): array;

    /**
     * @param list<string>|null $actionFilters
     */
    public function countFiltered(
        ?string $actionFilter = null,
        ?array $actionFilters = null,
        ?string $search = null,
        ?\DateTimeImmutable $from = null,
        ?\DateTimeImmutable $to = null,
    ): int;
}
