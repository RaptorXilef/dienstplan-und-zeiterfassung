<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Persistence;

use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class DoctrineTimesheetSignatureChangeNotifier implements TimesheetSignatureChangeNotifierInterface
{
    public function __construct(
        private TimesheetSignatureRepositoryInterface $signatureRepository,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
    ) {
    }

    public function notifyMonthDataChanged(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        string $source,
        ?AuthenticatedActorInterface $actor = null,
        array $metadata = [],
    ): void {
        if ($month < 1 || $month > 12) {
            return;
        }

        $activeSignature = $this->signatureRepository->findActiveForMonth($facilityId, $staffId, $year, $month);
        if ($activeSignature === null) {
            return;
        }

        $this->auditRecorder?->recordAuditEvent(
            actor: $actor,
            action: 'timesheet.modified_after_signature',
            targetType: 'timesheet_signature',
            targetId: $activeSignature->getId(),
            metadata: array_merge($metadata, [
                'facility_id' => $facilityId->toString(),
                'staff_id' => $staffId->toString(),
                'year' => $year,
                'month' => $month,
                'source' => $source,
                'previous_snapshot_hash' => $activeSignature->getSnapshotHashSha256(),
                'revision' => $activeSignature->getRevision(),
            ]),
        );
    }
}
