<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class IdleTimeoutSettingsDto
{
    public function __construct(
        public int $minSeconds,
        public int $maxSeconds,
        public int $normalDefaultSeconds,
        public int $kioskDefaultSeconds,
        public int $warningDefaultSeconds,
    ) {
    }
}
