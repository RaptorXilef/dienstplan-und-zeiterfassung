<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Contracts\Security\SecretRotationSummary;
use App\SharedKernel\Infrastructure\Persistence\EncryptedTableColumnRotator;

final readonly class AbsenceRequestsFieldEncryptionRotationParticipant implements SecretRotationParticipantInterface
{
    public function __construct(
        private EncryptedTableColumnRotator $rotator,
    ) {
    }

    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary
    {
        return $this->rotator->rotateTables(
            tablesAndColumns: [
                'absence_requests' => [
                    'employee_note',
                    'decision_reason',
                    'quota_warning_summary',
                    'cancellation_reason',
                    'cancellation_decision_reason',
                    'employee_confirmation_note',
                ],
                'sick_leave_records' => ['note', 'certificate_request_note'],
                'time_correction_requests' => ['reason', 'decision_reason'],
                'remote_work_requests' => ['reason', 'decision_reason'],
            ],
            encryptor: $encryptor,
            dryRun: $dryRun,
        );
    }
}
