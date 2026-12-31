<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class TeamPresenceRecordInput
{
    /**
     * @param list<TimeInterval> $workIntervals
     * @param list<TimeInterval> $breakIntervals
     */
    public function __construct(
        public string $staffId,
        public ?string $areaId,
        public bool $isSpecialist,
        public array $workIntervals,
        public array $breakIntervals,
        public ?\DateTimeImmutable $openSegmentCapAt = null,
    ) {
    }
}
