<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class ShiftValidationResult
{
    /**
     * @param list<ShiftValidationError> $errors
     */
    public function __construct(
        public array $errors = [],
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function hasCode(ShiftValidationErrorCode $code): bool
    {
        foreach ($this->errors as $error) {
            if ($error->code === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ShiftValidationErrorCode>
     */
    public function codes(): array
    {
        return array_map(
            static fn (ShiftValidationError $error): ShiftValidationErrorCode => $error->code,
            $this->errors,
        );
    }
}
