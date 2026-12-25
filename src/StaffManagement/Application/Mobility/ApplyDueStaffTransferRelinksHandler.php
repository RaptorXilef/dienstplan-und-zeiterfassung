<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Identity\StaffUserTransferPortInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\DueStaffTransferRelinkProcessorInterface;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class ApplyDueStaffTransferRelinksHandler implements DueStaffTransferRelinkProcessorInterface
{
    public function __construct(
        private StaffTransferRepositoryInterface $transferRepository,
        private StaffUserTransferPortInterface $userTransferPort,
        private SecurityAuditRecorderInterface $auditRecorder,
    ) {
    }

    public function processDueRelinks(\DateTimeImmutable $asOfDate): int
    {
        $pending = $this->transferRepository->findPendingUserRelinks($asOfDate);
        $relinkedCount = 0;

        foreach ($pending as $transfer) {
            $relinkedUserId = $this->userTransferPort->relinkUserToTransferredStaff(
                sourceFacilityId: FacilityId::fromString($transfer->sourceFacilityId),
                sourceStaffId: StaffId::fromString($transfer->sourceStaffId),
                targetFacilityId: FacilityId::fromString($transfer->targetFacilityId),
                targetStaffId: StaffId::fromString($transfer->targetStaffId),
            );

            $this->transferRepository->markUserRelinked($transfer->id, $asOfDate);

            if ($relinkedUserId !== null) {
                ++$relinkedCount;
                $this->auditRecorder->recordAuditEvent(
                    actor: null,
                    action: 'staff.transferred',
                    targetType: 'staff_transfer',
                    targetId: $transfer->id,
                    metadata: [
                        'phase' => 'user_relinked',
                        'user_id' => $relinkedUserId->toString(),
                        'source_facility_id' => $transfer->sourceFacilityId,
                        'target_facility_id' => $transfer->targetFacilityId,
                        'target_staff_id' => $transfer->targetStaffId,
                        'effective_date' => $transfer->effectiveDate,
                    ],
                );
            }
        }

        return $relinkedCount;
    }
}
