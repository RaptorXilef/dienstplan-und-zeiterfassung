<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class EmergencyBreachResetResult
{
    public function __construct(
        public string $scope,
        public int $targetedUsers,
        public int $totpResetCount,
        public bool $includePasskeys,
        public int $deletedPasskeysCount,
    ) {
    }
}
