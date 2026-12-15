<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class DailyShiftDraft
{
    /**
     * @param list<ShiftBlockInput> $additionalBlocks
     * @param list<ShiftBlockInput> $actualAdditionalBlocks
     */
    public function __construct(
        public ?ShiftBlockInput $firstBlock = null,
        public ?ShiftBlockInput $secondBlock = null,
        public ?string $note = null,
        public array $additionalBlocks = [],
        public ?ShiftBlockInput $actualFirstBlock = null,
        public ?ShiftBlockInput $actualSecondBlock = null,
        public array $actualAdditionalBlocks = [],
    ) {
    }

    public function hasAnyTimeEntry(): bool
    {
        if ($this->firstBlock !== null && !$this->firstBlock->isEmpty()) {
            return true;
        }

        if ($this->secondBlock !== null && !$this->secondBlock->isEmpty()) {
            return true;
        }

        foreach ($this->additionalBlocks as $block) {
            if (!$block->isEmpty()) {
                return true;
            }
        }

        if ($this->actualFirstBlock !== null && !$this->actualFirstBlock->isEmpty()) {
            return true;
        }

        if ($this->actualSecondBlock !== null && !$this->actualSecondBlock->isEmpty()) {
            return true;
        }

        foreach ($this->actualAdditionalBlocks as $block) {
            if (!$block->isEmpty()) {
                return true;
            }
        }

        return false;
    }

    public function hasAnyEntry(): bool
    {
        if ($this->hasAnyTimeEntry()) {
            return true;
        }

        return $this->note !== null && trim($this->note) !== '';
    }
}
