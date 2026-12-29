<?php

declare(strict_types=1);

namespace App\Notifications\Application\Mail;

use App\Contracts\Notifications\MailOutboxPriority;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\MailOutboxRepositoryInterface;
use App\Notifications\Domain\Mail\MailOutboxBackoffPolicy;
use App\Notifications\Domain\Mail\SecretSanitizer;
use App\Notifications\Infrastructure\Mail\OutboundMailerService;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Infrastructure\Concurrency\AdvisoryFileLockService;
use Psr\Log\LoggerInterface;

final readonly class MailOutboxProcessor
{
    public function __construct(
        private MailConfigurationRepositoryInterface $configRepository,
        private MailOutboxRepositoryInterface $outboxRepository,
        private OutboundMailerService $outboundMailer,
        private ClockInterface $clock,
        private MailOutboxBackoffPolicy $backoffPolicy = new MailOutboxBackoffPolicy(),
        private SecretSanitizer $sanitizer = new SecretSanitizer(),
        private ?AdvisoryFileLockService $lockService = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Processes System mail AND all Carrier/Facility configs where custom_cron_enabled === false.
     * Strictly skips any config with custom_cron_enabled === true.
     */
    public function processGlobal(
        ?int $limitOverride = null,
        bool $dryRun = false,
        bool $purge = true,
    ): MailOutboxRunSummary {
        $now = $this->clock->now();
        $configs = $this->configRepository->findAllActiveForGlobalCron();

        $reclaimedLocks = 0;
        $claimed = 0;
        $sent = 0;
        $retried = 0;
        $failed = 0;
        $rateLimited = 0;

        $remainingGlobalLimit = $limitOverride !== null ? max(1, $limitOverride) : null;

        foreach ($configs as $config) {
            if ($config->isCustomCronEnabled()) {
                continue;
            }

            if ($remainingGlobalLimit !== null && $remainingGlobalLimit <= 0) {
                $rateLimited += $this->outboxRepository->countDuePending($config->getId(), $now);
                continue;
            }

            $configSummary = $this->processSingleConfig(
                config: $config,
                now: $now,
                limitOverride: $remainingGlobalLimit,
                dryRun: $dryRun,
            );

            $reclaimedLocks += $configSummary->reclaimedLocks;
            $claimed += $configSummary->claimed;
            $sent += $configSummary->sent;
            $retried += $configSummary->retried;
            $failed += $configSummary->failed;
            $rateLimited += $configSummary->rateLimited;

            if ($remainingGlobalLimit !== null) {
                $remainingGlobalLimit = max(0, $remainingGlobalLimit - $configSummary->claimed);
            }
        }

        $purged = (!$dryRun && $purge) ? $this->purgeOldEntries() : 0;

        return new MailOutboxRunSummary(
            reclaimedLocks: $reclaimedLocks,
            claimed: $claimed,
            sent: $sent,
            retried: $retried,
            failed: $failed,
            rateLimited: $rateLimited,
            purged: $purged,
        );
    }

    /**
     * Processes EXCLUSIVELY mail_outbox rows belonging to a single mail_config_id.
     */
    public function processConfig(
        string $configId,
        ?int $limitOverride = null,
        bool $dryRun = false,
        bool $purge = false,
    ): MailOutboxRunSummary {
        $config = $this->configRepository->findById($configId);
        if ($config === null || !$config->isActive()) {
            return new MailOutboxRunSummary();
        }

        $now = $this->clock->now();
        $summary = $this->processSingleConfig(
            config: $config,
            now: $now,
            limitOverride: $limitOverride !== null ? max(1, $limitOverride) : null,
            dryRun: $dryRun,
        );

        $purged = (!$dryRun && $purge) ? $this->purgeOldEntries() : 0;

        return new MailOutboxRunSummary(
            reclaimedLocks: $summary->reclaimedLocks,
            claimed: $summary->claimed,
            sent: $summary->sent,
            retried: $summary->retried,
            failed: $summary->failed,
            rateLimited: $summary->rateLimited,
            purged: $purged,
        );
    }

    public function purgeOldEntries(int $retentionDays = MailOutboxBackoffPolicy::DEFAULT_RETENTION_DAYS): int
    {
        $days = max(1, $retentionDays);
        $cutoff = $this->clock->now()->modify(sprintf('-%d days', $days));

        return $this->outboxRepository->purgeCompletedBefore($cutoff);
    }

    private function processSingleConfig(
        MailConfigurationEntity $config,
        \DateTimeImmutable $now,
        ?int $limitOverride,
        bool $dryRun,
    ): MailOutboxRunSummary {
        $configId = $config->getId();

        $lockHandle = null;
        if (!$dryRun && $this->lockService !== null) {
            $lockHandle = $this->lockService->tryAcquire('mail_outbox_config_'.$configId);
            if ($lockHandle === null) {
                $this->logger?->warning('Mail outbox processing for config {configId} skipped because another worker holds the advisory lock.', [
                    'configId' => $configId,
                ]);

                return new MailOutboxRunSummary();
            }
        }

        try {
            return $this->processSingleConfigLocked($config, $now, $limitOverride, $dryRun);
        } finally {
            $lockHandle?->release();
        }
    }

    private function processSingleConfigLocked(
        MailConfigurationEntity $config,
        \DateTimeImmutable $now,
        ?int $limitOverride,
        bool $dryRun,
    ): MailOutboxRunSummary {
        $configId = $config->getId();
        $staleBefore = $now->modify(sprintf('-%d seconds', MailOutboxBackoffPolicy::STALE_LOCK_TIMEOUT_SECONDS));

        $reclaimedLocks = $dryRun ? 0 : $this->outboxRepository->reclaimStaleLocks($staleBefore, $configId);
        $dueCount = $this->outboxRepository->countDuePending($configId, $now);

        if ($dueCount === 0) {
            return new MailOutboxRunSummary(reclaimedLocks: $reclaimedLocks);
        }

        $sentLastHour = $this->outboxRepository->countSentSince($configId, $now->modify('-1 hour'));
        $sentLastDay = $this->outboxRepository->countSentSince($configId, $now->modify('-24 hours'));

        $perRunLimit = max(1, $config->getRateLimitPerRun());
        $perHourLimit = $config->getRateLimitPerHour();
        $perDayLimit = $config->getRateLimitPerDay();

        $remainingHour = $perHourLimit > 0 ? max(0, $perHourLimit - $sentLastHour) : PHP_INT_MAX;
        $remainingDay = $perDayLimit > 0 ? max(0, $perDayLimit - $sentLastDay) : PHP_INT_MAX;

        $effectiveBatch = min(
            $perRunLimit,
            $limitOverride ?? PHP_INT_MAX,
            $remainingHour,
            $remainingDay,
        );

        if ($effectiveBatch <= 0) {
            return new MailOutboxRunSummary(
                reclaimedLocks: $reclaimedLocks,
                rateLimited: $dueCount,
            );
        }

        $rateLimited = max(0, $dueCount - $effectiveBatch);
        if ($dryRun) {
            return new MailOutboxRunSummary(
                reclaimedLocks: $reclaimedLocks,
                claimed: min($dueCount, $effectiveBatch),
                rateLimited: $rateLimited,
            );
        }

        $candidateIds = $this->outboxRepository->findDuePendingIds($configId, $now, $effectiveBatch);

        $claimed = 0;
        $sent = 0;
        $retried = 0;
        $failed = 0;

        foreach ($candidateIds as $entryId) {
            if (!$this->outboxRepository->tryClaimForProcessing($entryId, $now)) {
                continue;
            }

            ++$claimed;

            try {
                $entry = $this->outboxRepository->findByIdFresh($entryId);
                if ($entry === null) {
                    continue;
                }

                $result = $this->outboundMailer->sendWithEntity($config, $entry->toOutboundEmailMessage());

                if ($result->success) {
                    $scrubSensitiveBody = $entry->getPriority() >= MailOutboxPriority::High->value;
                    $entry->markSent($now, $scrubSensitiveBody);
                    $this->outboxRepository->save($entry);
                    ++$sent;
                    continue;
                }

                $safeError = $this->sanitizer->sanitizeErrorMessage(
                    $result->errorMessage ?? 'Unbekannter Versandfehler.',
                );

                if ($result->disabled) {
                    $entry->markFailed($safeError);
                    $this->outboxRepository->save($entry);
                    ++$failed;
                    continue;
                }

                $completedAttempts = max(1, $entry->getAttempts());

                if ($this->backoffPolicy->shouldRetry($completedAttempts, $entry->getMaxAttempts(), $safeError)) {
                    $nextAttemptAt = $this->backoffPolicy->calculateNextAttemptAt($completedAttempts, $now);
                    $entry->scheduleRetry($nextAttemptAt, $safeError);
                    ++$retried;
                } else {
                    $entry->markFailed($safeError);
                    ++$failed;
                }

                $this->outboxRepository->save($entry);
            } catch (\Throwable $exception) {
                $safeError = $this->sanitizer->sanitizeErrorMessage($exception->getMessage());
                $this->outboxRepository->markEntryFailedById($entryId, $safeError);
                $this->logger?->warning('Mail outbox entry {entryId} failed during hydration or delivery and was isolated: {error}', [
                    'entryId' => $entryId,
                    'configId' => $configId,
                    'error' => $safeError,
                ]);
                ++$failed;
            }
        }

        return new MailOutboxRunSummary(
            reclaimedLocks: $reclaimedLocks,
            claimed: $claimed,
            sent: $sent,
            retried: $retried,
            failed: $failed,
            rateLimited: $rateLimited,
        );
    }
}
