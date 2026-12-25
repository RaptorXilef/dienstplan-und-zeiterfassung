<?php

declare(strict_types=1);

namespace App\Contracts\Support;

use App\SharedKernel\Domain\UserId;

interface AssignedSupportTicketLookupInterface
{
    /**
     * Returns open and in-progress tickets directly assigned to the given admin,
     * sorted by urgency_rank DESC, created_at ASC.
     *
     * @return list<AssignedSupportTicketSummary>
     */
    public function findActiveAssignedToAdmin(UserId $adminUserId, int $limit = 20): array;

    public function countOpenOrInProgress(): int;
}
