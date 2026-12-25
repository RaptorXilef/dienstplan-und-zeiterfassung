<?php

declare(strict_types=1);

namespace App\Identity\Application\Retention;

use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Contracts\Support\SupportTicketUserCleanupInterface;
use App\Contracts\Workspace\DueStaffTransferRelinkProcessorInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\ClockInterface;

final readonly class ProcessAccountRetentionHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserPasskeyRepositoryInterface $passkeyRepository,
        private PasswordResetTokenRepositoryInterface $passwordResetTokenRepository,
        private KioskDeviceEnrollmentRepositoryInterface $kioskEnrollmentRepository,
        private AvatarStorageService $avatarStorage,
        private SecurityAuditLogger $auditLogger,
        private ClockInterface $clock,
        private AccountLifecyclePolicy $lifecyclePolicy = new AccountLifecyclePolicy(),
        private ?RegionalLeadScopeManagerInterface $regionalLeadScopeManager = null,
        private ?LeadApproverManagerInterface $leadApproverManager = null,
        private ?DueStaffTransferRelinkProcessorInterface $dueTransferRelinkProcessor = null,
        private ?SupportTicketUserCleanupInterface $supportTicketCleanup = null,
    ) {
    }

    public function handle(ProcessAccountRetentionCommand $command): AccountRetentionResult
    {
        $now = $this->clock->now();
        $evaluatedDate = $now->format('Y-m-d');

        if (!$command->dryRun) {
            $this->dueTransferRelinkProcessor?->processDueRelinks($now);
        }

        $allUsers = $this->userRepository->findAllOrdered();

        $lockedCount = 0;
        $anonymizedCount = 0;
        $alreadyProcessedCount = 0;
        $scheduledExitCount = 0;
        $pendingDeletionCount = 0;
        $previewItems = [];

        $activeSuperAdminCount = $this->userRepository->countActiveSuperAdmins();

        foreach ($allUsers as $user) {
            if ($user->isAnonymized()) {
                ++$alreadyProcessedCount;
                continue;
            }

            // Step A: Finalize expired accessEndDate accounts
            $needsFinalization = $this->lifecyclePolicy->needsExitDateFinalization(
                isActive: $user->isActive(),
                deactivatedAt: $user->getDeactivatedAt(),
                accessEndDate: $user->getAccessEndDate(),
                anonymizedAt: $user->getAnonymizedAt(),
                now: $now,
            );

            $simulatedActive = $user->isActive();
            $simulatedDeactivatedAt = $user->getDeactivatedAt();
            $simulatedScheduledDeletionAt = $user->getScheduledDeletionAt();

            if ($needsFinalization) {
                if ($user->isSuperAdmin() && $activeSuperAdminCount <= 1) {
                    continue;
                }

                ++$lockedCount;
                $referenceDate = $user->getAccessEndDate() ?? $now;
                if ($simulatedScheduledDeletionAt === null && !$user->isSuperAdmin()) {
                    $simulatedScheduledDeletionAt = $this->lifecyclePolicy->calculateScheduledDeletionAt(
                        $referenceDate,
                        AccountLifecyclePolicy::DEFAULT_RETENTION_YEARS,
                    );
                }

                $previewItems[] = new AccountRetentionPreviewItem(
                    userId: $user->getIdString(),
                    displayName: $user->getDisplayName(),
                    email: $user->getEmail(),
                    roleLabel: $user->highestRole()->label(),
                    action: 'lock_expired',
                    accessEndDateIso: $user->getAccessEndDateIso(),
                    scheduledDeletionAtIso: $simulatedScheduledDeletionAt?->format('Y-m-d'),
                );

                $simulatedActive = false;
                $simulatedDeactivatedAt = $now;

                if (!$command->dryRun) {
                    $reason = $user->getDeactivationReason() ?? sprintf(
                        'Automatisches Zugangsende nach Austrittsdatum (%s)',
                        $user->getAccessEndDate()?->format('d.m.Y') ?? $evaluatedDate,
                    );

                    $user->deactivateWithLifecycle(
                        now: $now,
                        reason: $reason,
                        scheduledDeletionAt: $simulatedScheduledDeletionAt,
                    );
                    $this->userRepository->save($user);
                    $deletedLeadApproverAssignments = $this->leadApproverManager?->clearForUser($user->getId()) ?? 0;
                    $this->supportTicketCleanup?->unassignAdmin($user->getId());

                    if ($user->isSuperAdmin()) {
                        --$activeSuperAdminCount;
                    }

                    $this->auditLogger->record(
                        actor: $command->actor,
                        action: SecurityAuditAction::UserAutoDeactivated,
                        targetType: 'user',
                        targetId: $user->getIdString(),
                        metadata: [
                            'source' => $command->source,
                            'access_end_date' => $user->getAccessEndDateIso(),
                            'scheduled_deletion_at' => $user->getScheduledDeletionAtIso(),
                            'evaluated_date' => $evaluatedDate,
                            'deleted_lead_approver_assignments' => $deletedLeadApproverAssignments,
                        ],
                    );
                }
            }

            // Step B: Anonymize deactivated/expired non-SuperAdmin accounts due for retention cleanup
            $dueForAnonymization = $this->lifecyclePolicy->isDueForRetentionAnonymization(
                role: $user->highestRole(),
                isActive: $simulatedActive,
                deactivatedAt: $simulatedDeactivatedAt,
                accessEndDate: $user->getAccessEndDate(),
                scheduledDeletionAt: $simulatedScheduledDeletionAt,
                anonymizedAt: $user->getAnonymizedAt(),
                now: $now,
            );

            if ($dueForAnonymization) {
                ++$anonymizedCount;
                $previewItems[] = new AccountRetentionPreviewItem(
                    userId: $user->getIdString(),
                    displayName: $user->getDisplayName(),
                    email: $user->getEmail(),
                    roleLabel: $user->highestRole()->label(),
                    action: 'anonymize',
                    accessEndDateIso: $user->getAccessEndDateIso(),
                    scheduledDeletionAtIso: $simulatedScheduledDeletionAt?->format('Y-m-d'),
                );

                if (!$command->dryRun) {
                    $previousAvatarFilename = $user->getAvatarFilename();
                    $scheduledDeletionIso = $user->getScheduledDeletionAtIso();

                    $deletedPasskeys = $this->passkeyRepository->deleteAllForUser($user->getId());
                    $deletedResetTokens = $this->passwordResetTokenRepository->deleteAllForUser($user->getId());
                    $deletedKioskEnrollments = $this->kioskEnrollmentRepository->deleteAllForUser($user->getId());
                    $deletedRegionalFacilities = $this->regionalLeadScopeManager?->clearAssignedFacilities($user->getId()) ?? 0;
                    $deletedLeadApproverAssignments = $this->leadApproverManager?->clearForUser($user->getId()) ?? 0;
                    $this->supportTicketCleanup?->anonymizeReporter($user->getId());
                    $this->supportTicketCleanup?->unassignAdmin($user->getId(), clearResolvedBy: true);

                    $anonymizedEmail = $this->lifecyclePolicy->anonymizedEmailFor($user->getId());
                    $anonymizedDisplayName = $this->lifecyclePolicy->anonymizedDisplayName();
                    $unusablePasswordHash = '!anonymized-'.bin2hex(random_bytes(32));

                    $user->anonymizeForRetention(
                        anonymizedEmail: $anonymizedEmail,
                        anonymizedDisplayName: $anonymizedDisplayName,
                        unusablePasswordHash: $unusablePasswordHash,
                        now: $now,
                    );
                    $this->userRepository->save($user);

                    $avatarRemoved = false;
                    if ($previousAvatarFilename !== null && $previousAvatarFilename !== '') {
                        $this->avatarStorage->delete($previousAvatarFilename);
                        $avatarRemoved = true;
                    }
                    $this->avatarStorage->deleteAllForUser($user->getId());

                    $this->auditLogger->record(
                        actor: $command->actor,
                        action: SecurityAuditAction::UserRetentionAnonymized,
                        targetType: 'user',
                        targetId: $user->getIdString(),
                        metadata: [
                            'source' => $command->source,
                            'scheduled_deletion_at' => $scheduledDeletionIso,
                            'evaluated_date' => $evaluatedDate,
                            'deleted_passkeys' => $deletedPasskeys,
                            'deleted_reset_tokens' => $deletedResetTokens,
                            'deleted_kiosk_enrollments' => $deletedKioskEnrollments,
                            'deleted_regional_facilities' => $deletedRegionalFacilities,
                            'deleted_lead_approver_assignments' => $deletedLeadApproverAssignments,
                            'avatar_removed' => $avatarRemoved,
                        ],
                    );
                }

                continue;
            }

            // Aggregate overview counters for admin dashboard
            if ($this->lifecyclePolicy->isEffectivelyActive(
                isActive: $simulatedActive,
                deactivatedAt: $simulatedDeactivatedAt,
                accessEndDate: $user->getAccessEndDate(),
                anonymizedAt: $user->getAnonymizedAt(),
                now: $now,
            )) {
                if ($user->getAccessEndDate() !== null) {
                    ++$scheduledExitCount;
                }
            } elseif ($simulatedScheduledDeletionAt !== null && !$user->isSuperAdmin()) {
                ++$pendingDeletionCount;
            }
        }

        if (!$command->dryRun && ($lockedCount > 0 || $anonymizedCount > 0 || $command->source === 'admin_ui')) {
            $metadata = [
                'source' => $command->source,
                'evaluated_date' => $evaluatedDate,
                'locked_count' => $lockedCount,
                'anonymized_count' => $anonymizedCount,
                'already_processed_count' => $alreadyProcessedCount,
            ];
            if ($command->clientIp !== null && $command->clientIp !== '') {
                $metadata['client_ip'] = $command->clientIp;
            }

            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::RetentionRunExecuted,
                targetType: 'system',
                targetId: null,
                metadata: $metadata,
            );
        }

        return new AccountRetentionResult(
            dryRun: $command->dryRun,
            evaluatedDate: $evaluatedDate,
            lockedCount: $lockedCount,
            anonymizedCount: $anonymizedCount,
            alreadyProcessedCount: $alreadyProcessedCount,
            scheduledExitCount: $scheduledExitCount,
            pendingDeletionCount: $pendingDeletionCount,
            previewItems: $previewItems,
        );
    }
}
