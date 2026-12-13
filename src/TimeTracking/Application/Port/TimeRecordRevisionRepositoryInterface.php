<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Port;

use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;

interface TimeRecordRevisionRepositoryInterface
{
    /**
     * @param list<string> $timeRecordIds
     *
     * @return array<string, list<TimeRecordRevisionEntity>>
     */
    public function findByTimeRecordIds(array $timeRecordIds): array;

    public function findLatestForRecord(string $timeRecordId): ?TimeRecordRevisionEntity;

    public function save(TimeRecordRevisionEntity $revision): void;
}
