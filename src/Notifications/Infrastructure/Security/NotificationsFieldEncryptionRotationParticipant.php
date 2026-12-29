<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Contracts\Security\SecretRotationSummary;
use App\SharedKernel\Infrastructure\Persistence\EncryptedTableColumnRotator;

final readonly class NotificationsFieldEncryptionRotationParticipant implements SecretRotationParticipantInterface
{
    public function __construct(
        private EncryptedTableColumnRotator $rotator,
    ) {
    }

    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary
    {
        return $this->rotator->rotateTables(
            tablesAndColumns: [
                'user_notifications' => ['title', 'body'],
                'mail_configurations' => ['custom_cron_secret_encrypted'],
                'mail_outbox' => ['subject', 'body_text', 'body_html'],
            ],
            encryptor: $encryptor,
            dryRun: $dryRun,
        );
    }
}
