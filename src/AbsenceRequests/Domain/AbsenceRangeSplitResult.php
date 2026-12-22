<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

final readonly class AbsenceRangeSplitResult
{
    /**
     * @param list<string>              $overlappingDates
     * @param list<AbsenceRangeSegment> $remainingSegments
     */
    public function __construct(
        public array $overlappingDates,
        public array $remainingSegments,
    ) {
    }

    public function hasOverlap(): bool
    {
        return $this->overlappingDates !== [];
    }

    public function isFullOverlap(): bool
    {
        return $this->overlappingDates !== [] && $this->remainingSegments === [];
    }

    public function isPartialOverlap(): bool
    {
        return $this->overlappingDates !== [] && $this->remainingSegments !== [];
    }

    public function overlappingCount(): int
    {
        return count($this->overlappingDates);
    }
}
