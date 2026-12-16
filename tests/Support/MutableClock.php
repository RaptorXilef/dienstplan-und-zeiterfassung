<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\Time\AppTimezone;

final class MutableClock implements ClockInterface
{
    private ?\DateTimeImmutable $fixedNow = null;

    public function setNow(?\DateTimeImmutable $now): void
    {
        $this->fixedNow = $now;
    }

    public function reset(): void
    {
        $this->fixedNow = null;
    }

    public function today(): \DateTimeImmutable
    {
        if ($this->fixedNow !== null) {
            return $this->fixedNow->setTime(0, 0, 0);
        }

        return new \DateTimeImmutable('today', AppTimezone::default());
    }

    public function now(): \DateTimeImmutable
    {
        if ($this->fixedNow !== null) {
            return $this->fixedNow;
        }

        return new \DateTimeImmutable('now', AppTimezone::default());
    }
}
