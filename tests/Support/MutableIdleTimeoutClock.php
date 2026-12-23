<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Contracts\Security\IdleTimeoutClockInterface;

final class MutableIdleTimeoutClock implements IdleTimeoutClockInterface
{
    private ?int $fixedTimestamp = null;

    public function freeze(int|\DateTimeInterface $at): void
    {
        $this->fixedTimestamp = $at instanceof \DateTimeInterface ? $at->getTimestamp() : $at;
    }

    public function advanceSeconds(int $seconds): void
    {
        $this->fixedTimestamp ??= time();

        $this->fixedTimestamp += $seconds;
    }

    public function reset(): void
    {
        $this->fixedTimestamp = null;
    }

    public function nowTimestamp(): int
    {
        return $this->fixedTimestamp ?? time();
    }
}
