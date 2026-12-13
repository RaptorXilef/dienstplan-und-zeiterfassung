<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

final readonly class ValidationErrorView
{
    public function __construct(
        public string $code,
        public string $message,
        public ?int $dayOfWeek = null,
        public ?int $blockNumber = null,
    ) {
    }

    /**
     * @return array{code: string, message: string, dayOfWeek: ?int, blockNumber: ?int}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
            'dayOfWeek' => $this->dayOfWeek,
            'blockNumber' => $this->blockNumber,
        ];
    }
}
