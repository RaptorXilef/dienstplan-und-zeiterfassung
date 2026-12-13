<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure;

use App\SharedKernel\Domain\ClockInterface;

final readonly class SystemClock implements ClockInterface
{
    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today');
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
