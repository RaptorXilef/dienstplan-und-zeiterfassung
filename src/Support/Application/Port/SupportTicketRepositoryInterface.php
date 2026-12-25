<?php

declare(strict_types=1);

namespace App\Support\Application\Port;

use App\SharedKernel\Domain\UserId;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;

interface SupportTicketRepositoryInterface
{
    public function save(SupportTicketEntity $ticket): void;

    public function findById(string $id): ?SupportTicketEntity;

    public function findMaxSequenceForYear(int $year): int;

    public function existsByTicketNumber(string $ticketNumber): bool;

    /**
     * @return list<SupportTicketEntity>
     */
    public function findForReporter(UserId $reporterUserId, int $limit = 100): array;

    /**
     * @return list<SupportTicketEntity>
     */
    public function findForAdmin(SupportTicketFilter $filter, int $limit = 200): array;

    /**
     * @return array{open: int, in_progress: int, resolved: int}
     */
    public function countByStatus(): array;

    /**
     * @param list<string> $ticketIds
     *
     * @return array<string, list<string>> map of ticketId => list of tagIds
     */
    public function findTagIdsByTicketIds(array $ticketIds): array;

    /**
     * @param list<string> $tagIds
     */
    public function replaceTicketTags(string $ticketId, array $tagIds): void;

    public function deleteTagLinksForTag(string $tagId): int;
}
