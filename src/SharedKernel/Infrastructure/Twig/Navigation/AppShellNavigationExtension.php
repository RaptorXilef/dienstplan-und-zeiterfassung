<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class AppShellNavigationExtension extends AbstractExtension
{
    public function __construct(
        private readonly AppShellNavigationBuilder $navigationBuilder,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('app_shell_navigation', $this->buildNavigation(...)),
        ];
    }

    public function buildNavigation(): AppShellNavigation
    {
        return $this->navigationBuilder->build();
    }
}
