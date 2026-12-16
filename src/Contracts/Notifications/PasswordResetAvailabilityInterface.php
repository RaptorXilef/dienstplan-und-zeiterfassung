<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

interface PasswordResetAvailabilityInterface
{
    public function isAnyActiveConfigAllowingPasswordReset(): bool;
}
