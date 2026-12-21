<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Contracts\Security\SecretRotationSummary;
use App\SharedKernel\Infrastructure\Persistence\EncryptedTableColumnRotator;

final readonly class TimeTrackingFieldEncryptionRotationParticipant implements SecretRotationParticipantInterface
{
    public function __construct(
        private EncryptedTableColumnRotator $rotator,
    ) {
    }

    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary
    {
        return $this->rotator->rotateTables(
            tablesAndColumns: [
                'time_records' => ['spontaneous_overtime_reason', 'early_start_reason', 'employee_dispute_note'],
                'time_record_revisions' => ['reason', 'employee_decision_note', 'previous_snapshot_json', 'new_snapshot_json'],
            ],
            encryptor: $encryptor,
            dryRun: $dryRun,
        );
    }
}
