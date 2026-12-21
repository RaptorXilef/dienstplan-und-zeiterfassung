<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Timeline;

final readonly class TimelineTick
{
    public function __construct(
        public float $x,
        public string $label,
        public bool $showLabel,
    ) {
    }
}
