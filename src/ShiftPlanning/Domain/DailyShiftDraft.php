<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class DailyShiftDraft
{
    public function __construct(
        public ?ShiftBlockInput $firstBlock = null,
        public ?ShiftBlockInput $secondBlock = null,
        public ?string $note = null,
    ) {
    }

    public function hasAnyTimeEntry(): bool
    {
        if ($this->firstBlock !== null && !$this->firstBlock->isEmpty()) {
            return true;
        }

        return $this->secondBlock !== null && !$this->secondBlock->isEmpty();
    }

    public function hasAnyEntry(): bool
    {
        if ($this->hasAnyTimeEntry()) {
            return true;
        }

        return $this->note !== null && trim($this->note) !== '';
    }
}
