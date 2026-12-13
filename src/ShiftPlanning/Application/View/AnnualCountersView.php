<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

final readonly class AnnualCountersView
{
    public function __construct(
        public int $bildungsurlaub,
        public int $krank,
        public int $kindkrank,
        public int $krankMitAttest,
        public int $karenztag,
    ) {
    }

    /**
     * @return array{bildungsurlaub: int, krank: int, kindkrank: int, krankMitAttest: int, karenztag: int}
     */
    public function toArray(): array
    {
        return [
            'bildungsurlaub' => $this->bildungsurlaub,
            'krank' => $this->krank,
            'kindkrank' => $this->kindkrank,
            'krankMitAttest' => $this->krankMitAttest,
            'karenztag' => $this->karenztag,
        ];
    }
}
