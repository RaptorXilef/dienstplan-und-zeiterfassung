<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

final readonly class TerminologyTermSummary
{
    public function __construct(
        public string $id,
        public int $level,
        public string $singular,
        public string $plural,
        public int $sortOrder,
        public bool $isProtected,
    ) {
    }
}
