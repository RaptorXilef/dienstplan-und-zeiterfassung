<?php

declare(strict_types=1);

namespace App\Notifications\Application\Mail;

final readonly class MailOutboxRunSummary
{
    public function __construct(
        public int $reclaimedLocks = 0,
        public int $claimed = 0,
        public int $sent = 0,
        public int $retried = 0,
        public int $failed = 0,
        public int $rateLimited = 0,
        public int $purged = 0,
    ) {
    }

    /**
     * Strictly numeric summary with zero PII for HTTP cron responses and logs.
     *
     * @return array{reclaimedLocks: int, claimed: int, sent: int, retried: int, failed: int, rateLimited: int, purged: int}
     */
    public function toArray(): array
    {
        return [
            'reclaimedLocks' => $this->reclaimedLocks,
            'claimed' => $this->claimed,
            'sent' => $this->sent,
            'retried' => $this->retried,
            'failed' => $this->failed,
            'rateLimited' => $this->rateLimited,
            'purged' => $this->purged,
        ];
    }
}
