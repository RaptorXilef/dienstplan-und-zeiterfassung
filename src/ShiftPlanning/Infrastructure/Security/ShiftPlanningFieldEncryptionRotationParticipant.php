<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Contracts\Security\SecretRotationSummary;
use App\SharedKernel\Infrastructure\Persistence\EncryptedTableColumnRotator;

final readonly class ShiftPlanningFieldEncryptionRotationParticipant implements SecretRotationParticipantInterface
{
    public function __construct(
        private EncryptedTableColumnRotator $rotator,
    ) {
    }

    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary
    {
        return $this->rotator->rotateTables(
            tablesAndColumns: [
                'shift_change_proposals' => [
                    'initiator_original_summary',
                    'partner_original_summary',
                    'reason',
                    'decision_reason',
                    'coverage_warning_summary',
                ],
            ],
            encryptor: $encryptor,
            dryRun: $dryRun,
        );
    }
}
