<?php

declare(strict_types=1);

namespace App\Identity\Application\Retention;

final readonly class AccountRetentionResult
{
    /**
     * @param list<AccountRetentionPreviewItem> $previewItems
     */
    public function __construct(
        public bool $dryRun,
        public string $evaluatedDate,
        public int $lockedCount,
        public int $anonymizedCount,
        public int $alreadyProcessedCount,
        public int $scheduledExitCount,
        public int $pendingDeletionCount,
        public array $previewItems = [],
        public bool $skippedDueToLock = false,
        public int $failedCount = 0,
    ) {
    }
}
