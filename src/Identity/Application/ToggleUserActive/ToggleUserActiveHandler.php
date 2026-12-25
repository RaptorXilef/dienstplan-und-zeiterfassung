<?php

declare(strict_types=1);

namespace App\Identity\Application\ToggleUserActive;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Support\SupportTicketUserCleanupInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ClockInterface;

final readonly class ToggleUserActiveHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private SecurityAuditLogger $auditLogger,
        private ?ClockInterface $clock = null,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
        private AccountLifecyclePolicy $lifecyclePolicy = new AccountLifecyclePolicy(),
        private ?LeadApproverManagerInterface $leadApproverManager = null,
        private ?SupportTicketUserCleanupInterface $supportTicketCleanup = null,
    ) {
    }

    public function handle(ToggleUserActiveCommand $command): UserEntity
    {
        $user = $this->userRepository->findById($command->targetUserId);
        if ($user === null) {
            throw new \InvalidArgumentException(sprintf('User "%s" was not found.', $command->targetUserId->toString()));
        }

        $targetFacility = $user->getFacilityId() !== null
            ? $this->facilityDirectory->findSummaryById($user->getFacilityId())
            : null;

        $this->userManagementPolicy->assertCanToggleActive(
            actor: $command->actor,
            targetUser: $user,
            targetFacility: $targetFacility,
            desiredActive: $command->active,
            activeSuperAdminCount: $this->userRepository->countActiveSuperAdmins(),
        );

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $clearedExpiredAccessEndDate = false;
        $deletedLeadApproverAssignments = 0;

        if ($command->active) {
            $shouldClearAccessEndDate = $command->clearAccessEndDate
                || ($command->newAccessEndDate === null && $this->lifecyclePolicy->isExpiredByAccessEndDate($user->getAccessEndDate(), $now));
            $clearedExpiredAccessEndDate = $shouldClearAccessEndDate && $user->getAccessEndDate() !== null;

            $user->reactivate(
                clearAccessEndDate: $shouldClearAccessEndDate,
                newAccessEndDate: $command->newAccessEndDate,
            );
        } else {
            $scheduledDeletionAt = null;
            if (!$user->isSuperAdmin()) {
                if ($command->scheduledDeletionAt !== null) {
                    $scheduledDeletionAt = $command->scheduledDeletionAt->setTime(0, 0, 0);
                    $this->lifecyclePolicy->assertValidScheduledDeletionAt($scheduledDeletionAt, $user->getAccessEndDate());
                } elseif ($command->retentionYears !== null) {
                    $scheduledDeletionAt = $this->lifecyclePolicy->calculateScheduledDeletionAt($now, $command->retentionYears);
                } else {
                    $scheduledDeletionAt = $user->getScheduledDeletionAt()
                        ?? $this->lifecyclePolicy->calculateScheduledDeletionAt($now, AccountLifecyclePolicy::DEFAULT_RETENTION_YEARS);
                }
            }

            $user->deactivateWithLifecycle(
                now: $now,
                reason: $command->reason,
                scheduledDeletionAt: $scheduledDeletionAt,
            );
            $deletedLeadApproverAssignments = $this->leadApproverManager?->clearForUser($user->getId()) ?? 0;
            $this->supportTicketCleanup?->unassignAdmin($user->getId());
        }

        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $command->actor,
            action: $command->active ? SecurityAuditAction::UserActivated : SecurityAuditAction::UserDeactivated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'email' => $user->getEmail(),
                'role' => $user->highestRole()->value,
                'active' => $command->active,
                'reason' => $user->getDeactivationReason(),
                'access_end_date' => $user->getAccessEndDateIso(),
                'scheduled_deletion_at' => $user->getScheduledDeletionAtIso(),
                'cleared_expired_access_end_date' => $clearedExpiredAccessEndDate,
                'deleted_lead_approver_assignments' => $deletedLeadApproverAssignments,
            ],
        );

        return $user;
    }
}
