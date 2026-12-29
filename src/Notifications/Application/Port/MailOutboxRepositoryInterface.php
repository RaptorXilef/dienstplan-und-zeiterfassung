<?php

declare(strict_types=1);

namespace App\Notifications\Application\Port;

use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;

interface MailOutboxRepositoryInterface
{
    public function save(MailOutboxEntity $entry): void;

    public function findByIdFresh(string $id): ?MailOutboxEntity;

    public function reclaimStaleLocks(\DateTimeImmutable $staleBefore, ?string $mailConfigId = null): int;

    public function countSentSince(string $mailConfigId, \DateTimeImmutable $since): int;

    public function countDuePending(string $mailConfigId, \DateTimeImmutable $now): int;

    /**
     * @return list<string>
     */
    public function findDuePendingIds(string $mailConfigId, \DateTimeImmutable $now, int $limit): array;

    public function tryClaimForProcessing(string $id, \DateTimeImmutable $lockedAt): bool;

    public function markEntryFailedById(string $id, string $sanitizedError): void;

    public function failPendingForConfig(string $mailConfigId, string $sanitizedReason): int;

    public function purgeCompletedBefore(\DateTimeImmutable $cutoff): int;

    /**
     * @return array{pending: int, sentLast24Hours: int, failed: int}
     */
    public function getStatusCountsForConfig(string $mailConfigId, \DateTimeImmutable $since24Hours): array;
}
