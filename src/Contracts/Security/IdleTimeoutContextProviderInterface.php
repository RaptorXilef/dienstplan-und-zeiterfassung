<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface IdleTimeoutContextProviderInterface
{
    public function getCurrentContext(): ?IdleTimeoutViewContext;
}
