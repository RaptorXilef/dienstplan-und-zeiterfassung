<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

final readonly class ShiftBlockView
{
    public function __construct(
        public ?string $start,
        public ?string $end,
    ) {
    }

    /**
     * @return array{start: ?string, end: ?string}
     */
    public function toArray(): array
    {
        return [
            'start' => $this->start,
            'end' => $this->end,
        ];
    }
}
