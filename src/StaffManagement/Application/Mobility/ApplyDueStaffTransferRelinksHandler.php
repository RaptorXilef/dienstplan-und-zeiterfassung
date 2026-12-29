<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Identity\StaffUserTransferPortInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\DueStaffTransferRelinkProcessorInterface;
use App\Contracts\Workspace\StaffTransferRecord;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ApplyDueStaffTransferRelinksHandler implements DueStaffTransferRelinkProcessorInterface
{
    public function __construct(
        private StaffTransferRepositoryInterface $transferRepository,
        private StaffUserTransferPortInterface $userTransferPort,
        private SecurityAuditRecorderInterface $auditRecorder,
        private ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function processDueRelinks(\DateTimeImmutable $asOfDate): int
    {
        $pending = $this->transferRepository->findPendingUserRelinks($asOfDate);
        $relinkedCount = 0;

        foreach ($pending as $transfer) {
            $processOne = function () use ($transfer, $asOfDate): bool {
                $locked = $this->transferRepository->findByIdForUpdate($transfer->id);
                if ($locked === null || $locked->userRelinkedAt !== null) {
                    return false;
                }

                return $this->relinkSingleTransfer($locked, $asOfDate);
            };

            if ($this->entityManager !== null) {
                $connection = $this->entityManager->getConnection();
                $connection->beginTransaction();

                try {
                    $didRelink = $processOne();
                    $connection->commit();
                } catch (\Throwable $exception) {
                    if ($connection->isTransactionActive()) {
                        $connection->rollBack();
                    }

                    throw $exception;
                }
            } else {
                $didRelink = $processOne();
            }

            if ($didRelink) {
                ++$relinkedCount;
            }
        }

        return $relinkedCount;
    }

    private function relinkSingleTransfer(StaffTransferRecord $transfer, \DateTimeImmutable $asOfDate): bool
    {
        $sourceFacilityId = FacilityId::fromString($transfer->sourceFacilityId);
        $sourceStaffId = StaffId::fromString($transfer->sourceStaffId);
        $targetFacilityId = FacilityId::fromString($transfer->targetFacilityId);
        $targetStaffId = StaffId::fromString($transfer->targetStaffId);

        $relinkedUserId = $this->userTransferPort->relinkUserToTransferredStaff(
            sourceFacilityId: $sourceFacilityId,
            sourceStaffId: $sourceStaffId,
            targetFacilityId: $targetFacilityId,
            targetStaffId: $targetStaffId,
        );

        if ($relinkedUserId !== null) {
            $this->transferRepository->markUserRelinked($transfer->id, $asOfDate);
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

            return true;
        }

        // Check whether a non-facility-scoped account (e.g. RegionalLead/Carrier) is still linked
        // vs. user deleted/anonymized, so non-facility roles leave a clear audit record.
        $remainingUser = $this->userTransferPort->findLinkedUserSummaryByStaff($sourceFacilityId, $sourceStaffId);
        $this->transferRepository->markUserRelinked($transfer->id, $asOfDate);

        if ($remainingUser !== null) {
            $this->auditRecorder->recordAuditEvent(
                actor: null,
                action: 'staff.transferred',
                targetType: 'staff_transfer',
                targetId: $transfer->id,
                metadata: [
                    'phase' => 'relink_skipped_non_facility_role',
                    'user_id' => $remainingUser->userId,
                    'role' => $remainingUser->roleValue,
                    'source_facility_id' => $transfer->sourceFacilityId,
                    'target_facility_id' => $transfer->targetFacilityId,
                    'effective_date' => $transfer->effectiveDate,
                ],
            );
        }

        return false;
    }
}
