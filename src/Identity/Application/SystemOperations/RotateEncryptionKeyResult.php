<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class RotateEncryptionKeyResult
{
    public function __construct(
        public int $totalInspected,
        public int $rotatedCount,
        public int $alreadyCurrentCount,
        public bool $dryRun,
        public bool $usesDedicatedEncryptionKey,
        public int $legacyPlaintextCount = 0,
    ) {
    }
}
