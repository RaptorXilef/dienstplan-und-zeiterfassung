<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

final readonly class NavGroup
{
    /**
     * @param list<NavItem> $items
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $section,
        public string $icon,
        public array $items,
        public bool $hasActiveItem,
        public bool $defaultExpanded = false,
    ) {
    }
}
