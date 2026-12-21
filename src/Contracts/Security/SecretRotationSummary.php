<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class SecretRotationSummary
{
    public function __construct(
        public int $totalInspected,
        public int $rotatedCount,
        public int $alreadyCurrentCount,
        public int $legacyPlaintextCount = 0,
    ) {
    }
}
