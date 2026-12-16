<?php

declare(strict_types=1);

namespace App\Identity\Domain\Security;

use App\Contracts\Security\SecretEncryptionException;

final class SecretCipherException extends SecretEncryptionException
{
}
