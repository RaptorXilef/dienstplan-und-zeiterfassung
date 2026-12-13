<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class SetupDetectionResult
{
    public function __construct(
        public SetupState $state,
        public string $driverName,
        public ?string $safeDiagnostic = null,
    ) {
    }
}
