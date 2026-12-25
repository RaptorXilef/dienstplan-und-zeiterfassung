<?php

declare(strict_types=1);

namespace App\Contracts\Support;

use App\SharedKernel\Domain\UserId;

interface SupportTicketUserCleanupInterface
{
    /**
     * Preserves ticket and message history while stripping author/reporter PII
     * (support_tickets.reporter_user_id / reporter_name_snapshot and
     * support_ticket_messages.author_user_id / author_name_snapshot set to NULL).
     */
    public function anonymizeReporter(UserId $userId): int;

    /**
     * Clears stale admin references (assigned_admin_user_id, in_progress_by_user_id, optionally resolved_by_user_id).
     */
    public function unassignAdmin(UserId $userId, bool $clearResolvedBy = false): int;
}
