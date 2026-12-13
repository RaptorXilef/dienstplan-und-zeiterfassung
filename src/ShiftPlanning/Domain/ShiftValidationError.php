<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class ShiftValidationError
{
    public function __construct(
        public ShiftValidationErrorCode $code,
        public string $message,
        public ?int $dayOfWeek = null,
        public ?int $blockNumber = null,
    ) {
        if ($dayOfWeek !== null && ($dayOfWeek < 1 || $dayOfWeek > 5)) {
            throw new \InvalidArgumentException(sprintf('Day of week must be between 1 and 5, got %d.', $dayOfWeek));
        }

        if ($blockNumber !== null && $blockNumber !== 1 && $blockNumber !== 2) {
            throw new \InvalidArgumentException(sprintf('Block number must be 1 or 2, got %d.', $blockNumber));
        }
    }
}
