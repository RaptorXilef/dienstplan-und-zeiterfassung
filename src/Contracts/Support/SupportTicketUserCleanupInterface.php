<?php

declare(strict_types=1);

namespace App\Contracts\Support;

use App\SharedKernel\Domain\UserId;

interface SupportTicketUserCleanupInterface
{
    /**
     * Preserves ticket history while stripping reporter PII (reporter_user_id = NULL, reporter_name_snapshot = NULL).
     */
    public function anonymizeReporter(UserId $userId): int;

    /**
     * Clears stale admin references (assigned_admin_user_id, in_progress_by_user_id, optionally resolved_by_user_id).
     */
    public function unassignAdmin(UserId $userId, bool $clearResolvedBy = false): int;
}
