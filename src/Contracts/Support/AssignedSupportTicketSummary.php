<?php

declare(strict_types=1);

namespace App\Contracts\Support;

final readonly class AssignedSupportTicketSummary
{
    /**
     * @param list<string> $tagNames
     */
    public function __construct(
        public string $id,
        public string $ticketNumber,
        public string $subject,
        public string $categoryLabel,
        public string $urgencyValue,
        public string $urgencyLabel,
        public string $urgencyBadgeVariant,
        public int $urgencyRank,
        public string $statusValue,
        public string $statusLabel,
        public ?string $inProgressByName,
        public array $tagNames,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
        public string $detailUrl,
    ) {
    }
}
