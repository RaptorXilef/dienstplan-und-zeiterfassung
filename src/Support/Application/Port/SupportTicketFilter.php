<?php

declare(strict_types=1);

namespace App\Support\Application\Port;

use App\SharedKernel\Domain\UserId;
use App\Support\Domain\SupportTicketUrgency;

final readonly class SupportTicketFilter
{
    /**
     * @param list<string> $tagIds
     */
    public function __construct(
        public string $status = 'active',
        public ?SupportTicketUrgency $urgency = null,
        public string $assignee = 'all',
        public array $tagIds = [],
        public ?string $search = null,
        public ?UserId $currentAdminUserId = null,
    ) {
    }
}
