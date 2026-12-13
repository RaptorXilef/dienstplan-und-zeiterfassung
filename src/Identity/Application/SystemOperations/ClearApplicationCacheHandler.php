<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Domain\SecurityAuditAction;

final readonly class ClearApplicationCacheHandler
{
    public function __construct(
        private ApplicationCacheClearerInterface $cacheClearer,
        private SecurityAuditLogger $auditLogger,
    ) {
    }

    public function handle(AuthenticatedActorInterface $actor): CacheClearResult
    {
        $result = $this->cacheClearer->clear();

        $this->auditLogger->record(
            actor: $actor,
            action: SecurityAuditAction::SystemCacheClearedViaBrowser,
            targetType: 'system',
            targetId: null,
            metadata: [
                'cleared_pools' => $result->clearedPools,
                'removed_files_count' => $result->removedFilesCount,
                'source' => 'browser',
            ],
        );

        return $result;
    }
}
