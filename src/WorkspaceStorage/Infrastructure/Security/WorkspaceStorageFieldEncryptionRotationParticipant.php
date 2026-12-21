<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Contracts\Security\SecretRotationSummary;
use App\SharedKernel\Infrastructure\Persistence\EncryptedTableColumnRotator;

final readonly class WorkspaceStorageFieldEncryptionRotationParticipant implements SecretRotationParticipantInterface
{
    public function __construct(
        private EncryptedTableColumnRotator $rotator,
    ) {
    }

    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary
    {
        return $this->rotator->rotateTables(
            tablesAndColumns: [
                'week_schedules' => ['facility_day_notices', 'published_snapshot_json'],
                'employee_week_entries' => ['days_data'],
                'staff_members' => ['birth_date', 'extended_profile_json'],
                'overtime_credits' => ['reason', 'revocation_reason'],
            ],
            encryptor: $encryptor,
            dryRun: $dryRun,
        );
    }
}
