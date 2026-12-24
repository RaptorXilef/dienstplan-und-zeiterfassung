<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig;

use App\Contracts\Security\ThemePreferenceProviderInterface;
use App\SharedKernel\Domain\ThemePreference;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ThemeExtension extends AbstractExtension
{
    public function __construct(
        private readonly ThemePreferenceProviderInterface $themePreferenceProvider,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('active_theme', $this->getActiveTheme(...)),
        ];
    }

    public function getActiveTheme(): string
    {
        try {
            return $this->themePreferenceProvider->resolveActiveTheme()->value;
        } catch (\Throwable) {
            return ThemePreference::System->value;
        }
    }
}
