<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class EmergencyBreachResetResult
{
    public function __construct(
        public int $totpResetCount,
        public int $deletedPasskeysCount,
    ) {
    }
}
