<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class EncryptLegacyDatabaseFieldsResult
{
    public function __construct(
        public int $totalInspected,
        public int $encryptedCount,
        public int $alreadyEncryptedCount,
        public int $legacyPlaintextCount,
        public bool $dryRun,
        public bool $usesDedicatedEncryptionKey,
    ) {
    }
}
