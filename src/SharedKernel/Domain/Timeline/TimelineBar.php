<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Timeline;

final readonly class TimelineBar
{
    public function __construct(
        public float $x,
        public float $y,
        public float $width,
        public float $height,
        public string $cssClass,
        public string $ariaTitle,
        public ?string $inlineLabel = null,
        public ?float $labelX = null,
        public ?float $labelY = null,
    ) {
    }
}
