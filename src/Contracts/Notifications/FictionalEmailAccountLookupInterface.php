<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

interface FictionalEmailAccountLookupInterface
{
    public function isEmailMarkedFictional(string $email): bool;
}
