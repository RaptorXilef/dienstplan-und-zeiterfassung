<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

final readonly class NavGroup
{
    /**
     * @param list<NavItem> $items     Level 2 primary items (relevance-sorted)
     * @param list<NavItem> $moreItems Level 3 collapsible "Weiteres" items (flat only, no children)
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $section,
        public string $icon,
        public array $items,
        public bool $hasActiveItem,
        public bool $defaultExpanded = false,
        public array $moreItems = [],
        public bool $hasActiveMoreItem = false,
        public ?string $contextHint = null,
    ) {
    }

    public function hasMoreItems(): bool
    {
        return $this->moreItems !== [];
    }
}
