<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

final readonly class NavItem
{
    /**
     * @param list<NavItem> $children
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $href,
        public string $icon,
        public bool $isActive = false,
        public ?int $badgeCount = null,
        public array $children = [],
        public bool $hasActiveChild = false,
        public ?string $subKey = null,
    ) {
    }

    public function hasChildren(): bool
    {
        return $this->children !== [];
    }
}
