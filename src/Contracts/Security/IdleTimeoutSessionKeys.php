<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final class IdleTimeoutSessionKeys
{
    public const string NORMAL_EXPIRES_AT = '_identity.idle_expires_at';
    public const string KIOSK_EXPIRES_AT = '_kiosk_idle_expires_at';
}
