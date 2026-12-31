<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class TeamPresenceChartSeries
{
    /**
     * @param list<array{minuteOfDay: int, label: string, actual: ?int}> $points
     */
    public function __construct(
        public string $key,
        public string $label,
        public int $employedCeiling,
        public int $scheduledTarget,
        public int $peakActual,
        public int $yMax,
        public array $points,
    ) {
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     employedCeiling: int,
     *     scheduledTarget: int,
     *     peakActual: int,
     *     yMax: int,
     *     points: list<array{minuteOfDay: int, label: string, actual: ?int}>
     * }
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'employedCeiling' => $this->employedCeiling,
            'scheduledTarget' => $this->scheduledTarget,
            'peakActual' => $this->peakActual,
            'yMax' => $this->yMax,
            'points' => $this->points,
        ];
    }
}
