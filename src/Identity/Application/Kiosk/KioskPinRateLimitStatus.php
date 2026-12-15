<?php

declare(strict_types=1);

namespace App\Identity\Application\Kiosk;

final readonly class KioskPinRateLimitStatus
{
    public function __construct(
        public bool $allowed,
        public int $remainingAttempts,
        public int $retryAfterSeconds,
    ) {
    }
}
