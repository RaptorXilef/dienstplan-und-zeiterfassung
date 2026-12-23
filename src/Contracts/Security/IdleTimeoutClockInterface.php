<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface IdleTimeoutClockInterface
{
    public function nowTimestamp(): int;
}
