<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

interface ClockInterface
{
    public function today(): \DateTimeImmutable;

    public function now(): \DateTimeImmutable;
}
