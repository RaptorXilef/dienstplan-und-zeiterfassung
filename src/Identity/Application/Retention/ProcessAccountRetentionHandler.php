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
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Infrastructure\Concurrency\AdvisoryFileLockService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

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
        private ?EntityManagerInterface $entityManager = null,
        private ?AdvisoryFileLockService $lockService = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ProcessAccountRetentionCommand $command): AccountRetentionResult
    {
        $now = $this->clock->now();
        $evaluatedDate = $now->format('Y-m-d');

        $lockHandle = null;
        if (!$command->dryRun && $this->lockService !== null) {
            $lockHandle = $this->lockService->tryAcquire('account_retention');
            if ($lockHandle === null) {
                $this->logger?->warning('Account retention run skipped because another retention job holds the advisory lock.', [
                    'source' => $command->source,
                ]);

                return new AccountRetentionResult(
                    dryRun: false,
                    evaluatedDate: $evaluatedDate,
                    lockedCount: 0,
                    anonymizedCount: 0,
                    alreadyProcessedCount: 0,
                    scheduledExitCount: 0,
                    pendingDeletionCount: 0,
                    previewItems: [],
                    skippedDueToLock: true,
                );
            }
        }

        try {
            return $this->executeRetention($command, $now, $evaluatedDate);
        } finally {
            $lockHandle?->release();
        }
    }

    private function executeRetention(
        ProcessAccountRetentionCommand $command,
        \DateTimeImmutable $now,
        string $evaluatedDate,
    ): AccountRetentionResult {
        if (!$command->dryRun) {
            try {
                $this->dueTransferRelinkProcessor?->processDueRelinks($now);
            } catch (\Throwable $exception) {
                $this->logger?->error('Due staff transfer relink processing failed before retention run: {message}', [
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $allUsers = $this->userRepository->findAllOrdered();
        /** @var list<UserId> $orderedUserIds */
        $orderedUserIds = array_map(
            static fn (UserEntity $u): UserId => $u->getId(),
            $allUsers,
        );

        $lockedCount = 0;
        $anonymizedCount = 0;
        $alreadyProcessedCount = 0;
        $scheduledExitCount = 0;
        $pendingDeletionCount = 0;
        $failedCount = 0;
        $previewItems = [];

        $activeSuperAdminCount = $this->userRepository->countActiveSuperAdmins();

        if ($command->dryRun) {
            foreach ($allUsers as $user) {
                if ($user->isAnonymized()) {
                    ++$alreadyProcessedCount;
                    continue;
                }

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
                }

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

                    continue;
                }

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

            return new AccountRetentionResult(
                dryRun: true,
                evaluatedDate: $evaluatedDate,
                lockedCount: $lockedCount,
                anonymizedCount: $anonymizedCount,
                alreadyProcessedCount: $alreadyProcessedCount,
                scheduledExitCount: $scheduledExitCount,
                pendingDeletionCount: $pendingDeletionCount,
                previewItems: $previewItems,
            );
        }

        // Live run: process each user in an isolated per-user DB transaction so a failure on User A
        // rolls back User A cleanly without closing the EntityManager or aborting User B.
        $entityClearedSinceInitialLoad = false;

        foreach ($orderedUserIds as $index => $userId) {
            $user = $entityClearedSinceInitialLoad
                ? $this->userRepository->findById($userId)
                : ($allUsers[$index] ?? $this->userRepository->findById($userId));

            if ($user === null) {
                continue;
            }

            if ($user->isAnonymized()) {
                ++$alreadyProcessedCount;
                continue;
            }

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

            $willLock = false;
            if ($needsFinalization) {
                if ($user->isSuperAdmin() && $activeSuperAdminCount <= 1) {
                    continue;
                }

                $willLock = true;
                $referenceDate = $user->getAccessEndDate() ?? $now;
                if ($simulatedScheduledDeletionAt === null && !$user->isSuperAdmin()) {
                    $simulatedScheduledDeletionAt = $this->lifecyclePolicy->calculateScheduledDeletionAt(
                        $referenceDate,
                        AccountLifecyclePolicy::DEFAULT_RETENTION_YEARS,
                    );
                }

                $simulatedActive = false;
                $simulatedDeactivatedAt = $now;
            }

            $dueForAnonymization = $this->lifecyclePolicy->isDueForRetentionAnonymization(
                role: $user->highestRole(),
                isActive: $simulatedActive,
                deactivatedAt: $simulatedDeactivatedAt,
                accessEndDate: $user->getAccessEndDate(),
                scheduledDeletionAt: $simulatedScheduledDeletionAt,
                anonymizedAt: $user->getAnonymizedAt(),
                now: $now,
            );

            if (!$willLock && !$dueForAnonymization) {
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

                continue;
            }

            $userPreviewItems = [];
            $wasSuperAdminLocked = false;
            $avatarFilenameToDelete = null;
            $deleteAllAvatarsForUser = false;

            $connection = $this->entityManager?->getConnection();
            $connection?->beginTransaction();

            try {
                if ($willLock) {
                    $userPreviewItems[] = new AccountRetentionPreviewItem(
                        userId: $user->getIdString(),
                        displayName: $user->getDisplayName(),
                        email: $user->getEmail(),
                        roleLabel: $user->highestRole()->label(),
                        action: 'lock_expired',
                        accessEndDateIso: $user->getAccessEndDateIso(),
                        scheduledDeletionAtIso: $simulatedScheduledDeletionAt?->format('Y-m-d'),
                    );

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
                        $wasSuperAdminLocked = true;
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

                if ($dueForAnonymization) {
                    $userPreviewItems[] = new AccountRetentionPreviewItem(
                        userId: $user->getIdString(),
                        displayName: $user->getDisplayName(),
                        email: $user->getEmail(),
                        roleLabel: $user->highestRole()->label(),
                        action: 'anonymize',
                        accessEndDateIso: $user->getAccessEndDateIso(),
                        scheduledDeletionAtIso: $simulatedScheduledDeletionAt?->format('Y-m-d'),
                    );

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

                    if ($previousAvatarFilename !== null && $previousAvatarFilename !== '') {
                        $avatarFilenameToDelete = $previousAvatarFilename;
                    }
                    $deleteAllAvatarsForUser = true;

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
                            'avatar_removed' => $avatarFilenameToDelete !== null,
                        ],
                    );
                }

                $this->entityManager?->flush();
                $connection?->commit();
            } catch (\Throwable $exception) {
                if ($connection !== null && $connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                if ($this->entityManager !== null) {
                    $this->entityManager->clear();
                    $entityClearedSinceInitialLoad = true;
                }
                ++$failedCount;
                $this->logger?->error('Account retention failed for user {userId}: {message}', [
                    'userId' => $userId->toString(),
                    'source' => $command->source,
                    'message' => $exception->getMessage(),
                ]);

                continue;
            }

            if ($willLock) {
                ++$lockedCount;
                if ($wasSuperAdminLocked) {
                    --$activeSuperAdminCount;
                }
            }
            if ($dueForAnonymization) {
                ++$anonymizedCount;
            } elseif ($simulatedScheduledDeletionAt !== null && !$user->isSuperAdmin()) {
                ++$pendingDeletionCount;
            }
            foreach ($userPreviewItems as $item) {
                $previewItems[] = $item;
            }

            // Filesystem avatar cleanup strictly AFTER commit succeeds
            if ($deleteAllAvatarsForUser) {
                try {
                    if ($avatarFilenameToDelete !== null) {
                        $this->avatarStorage->delete($avatarFilenameToDelete);
                    }
                    $this->avatarStorage->deleteAllForUser($userId);
                } catch (\Throwable $exception) {
                    $this->logger?->warning('Post-commit avatar cleanup failed for anonymized user {userId}: {message}', [
                        'userId' => $userId->toString(),
                        'message' => $exception->getMessage(),
                    ]);
                }
            }
        }

        if ($lockedCount > 0 || $anonymizedCount > 0 || $command->source === 'admin_ui') {
            $metadata = [
                'source' => $command->source,
                'evaluated_date' => $evaluatedDate,
                'locked_count' => $lockedCount,
                'anonymized_count' => $anonymizedCount,
                'already_processed_count' => $alreadyProcessedCount,
                'failed_count' => $failedCount,
            ];
            if ($command->clientIp !== null && $command->clientIp !== '') {
                $metadata['client_ip'] = $command->clientIp;
            }

            try {
                $this->auditLogger->record(
                    actor: $command->actor,
                    action: SecurityAuditAction::RetentionRunExecuted,
                    targetType: 'system',
                    targetId: null,
                    metadata: $metadata,
                );
            } catch (\Throwable $exception) {
                $this->logger?->error('Post-commit retention summary audit failed: {message}', [
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        return new AccountRetentionResult(
            dryRun: false,
            evaluatedDate: $evaluatedDate,
            lockedCount: $lockedCount,
            anonymizedCount: $anonymizedCount,
            alreadyProcessedCount: $alreadyProcessedCount,
            scheduledExitCount: $scheduledExitCount,
            pendingDeletionCount: $pendingDeletionCount,
            previewItems: $previewItems,
            skippedDueToLock: false,
            failedCount: $failedCount,
        );
    }
}
