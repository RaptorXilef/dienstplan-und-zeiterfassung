<?php

declare(strict_types=1);

namespace App\Contracts\Security;

interface SecretRotationParticipantInterface
{
    /**
     * Inspects and (when $dryRun is false) re-encrypts all encrypted secrets owned by this slice.
     * Must throw an exception if any stored secret cannot be decrypted so key rotation aborts safely.
     */
    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary;
}
