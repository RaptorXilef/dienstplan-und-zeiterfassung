<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\SharedKernel\Domain\UserId;

interface StepUpProofStoreInterface
{
    public const int DEFAULT_TTL_SECONDS = 120;

    public function issueProof(
        UserId $userId,
        MaintenanceAction $action,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): string;

    public function consumeValidProof(
        UserId $userId,
        MaintenanceAction $action,
        string $proofToken,
    ): bool;

    public function issueActionProof(
        UserId $userId,
        string $actionKey,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): string;

    public function consumeValidActionProof(
        UserId $userId,
        string $actionKey,
        string $proofToken,
    ): bool;
}
