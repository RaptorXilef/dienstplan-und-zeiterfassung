<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig;

use App\Contracts\Security\IdleTimeoutContextProviderInterface;
use App\Contracts\Security\IdleTimeoutViewContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class IdleTimeoutExtension extends AbstractExtension
{
    public function __construct(
        private readonly IdleTimeoutContextProviderInterface $contextProvider,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('idle_timeout_context', $this->getContext(...)),
        ];
    }

    public function getContext(): ?IdleTimeoutViewContext
    {
        try {
            return $this->contextProvider->getCurrentContext();
        } catch (\Throwable) {
            return null;
        }
    }
}
