<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface SystemIdleTimeoutSettingsProviderInterface
{
    public function getSettings(): IdleTimeoutSettingsDto;
}
