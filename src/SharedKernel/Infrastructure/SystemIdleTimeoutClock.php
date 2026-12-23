<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure;

use App\Contracts\Security\IdleTimeoutClockInterface;

final readonly class SystemIdleTimeoutClock implements IdleTimeoutClockInterface
{
    public function nowTimestamp(): int
    {
        return time();
    }
}
