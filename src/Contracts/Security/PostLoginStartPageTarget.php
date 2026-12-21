<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\StartPagePreference;

final readonly class PostLoginStartPageTarget
{
    /**
     * @param array<string, string> $routeParams
     */
    public function __construct(
        public StartPagePreference $resolvedPreference,
        public string $routeName,
        public array $routeParams = [],
    ) {
    }
}
