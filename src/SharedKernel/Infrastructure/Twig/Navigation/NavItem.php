<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

final readonly class NavItem
{
    public function __construct(
        public string $key,
        public string $label,
        public string $href,
        public string $icon,
        public bool $isActive = false,
        public ?int $badgeCount = null,
    ) {
    }
}
