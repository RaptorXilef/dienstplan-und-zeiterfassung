<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class RestPeriodViolation
{
    public function __construct(
        public int $observedRestMinutes,
        public int $requiredRestMinutes,
        public string $message,
    ) {
    }
}
