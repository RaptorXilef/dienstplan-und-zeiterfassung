<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

enum StepUpMethod: string
{
    case Totp = 'totp';
    case Passkey = 'passkey';
}
