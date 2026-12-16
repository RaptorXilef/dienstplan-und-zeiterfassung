<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

interface FictionalEmailCheckerInterface
{
    public function isFictionalOrNonRoutable(
        string $email,
        ?string $carrierShortCode = null,
        ?string $carrierLoginDomainSuffix = null,
    ): bool;
}
