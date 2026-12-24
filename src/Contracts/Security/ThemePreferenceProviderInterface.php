<?php

declare(strict_types=1);

namespace App\Contracts\Security;

use App\SharedKernel\Domain\ThemePreference;

interface ThemePreferenceProviderInterface
{
    public function resolveActiveTheme(): ThemePreference;
}
