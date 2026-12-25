<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

final class LoginThrottledException extends CustomUserMessageAuthenticationException
{
    public function __construct(
        string $message,
    ) {
        parent::__construct($message);
    }
}
