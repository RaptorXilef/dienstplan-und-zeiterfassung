<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

final readonly class FacilitySwitcherItem
{
    public function __construct(
        public string $id,
        public string $name,
        public string $href,
        public bool $isCurrent,
    ) {
    }
}
