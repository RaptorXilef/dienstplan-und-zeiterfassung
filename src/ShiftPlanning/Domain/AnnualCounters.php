<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class AnnualCounters
{
    public function __construct(
        public int $bildungsurlaub = 0,
        public int $krank = 0,
        public int $kindkrank = 0,
        public int $krankMitAttest = 0,
        public int $karenztag = 0,
    ) {
        if (
            $bildungsurlaub < 0
            || $krank < 0
            || $kindkrank < 0
            || $krankMitAttest < 0
            || $karenztag < 0
        ) {
            throw new \InvalidArgumentException('Annual counters must be non-negative integers.');
        }
    }

    public function add(self $other): self
    {
        return new self(
            bildungsurlaub: $this->bildungsurlaub + $other->bildungsurlaub,
            krank: $this->krank + $other->krank,
            kindkrank: $this->kindkrank + $other->kindkrank,
            krankMitAttest: $this->krankMitAttest + $other->krankMitAttest,
            karenztag: $this->karenztag + $other->karenztag,
        );
    }
}
