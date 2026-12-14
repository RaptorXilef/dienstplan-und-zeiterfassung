<?php

declare(strict_types=1);

namespace App\Automation\Domain;

use App\SharedKernel\Domain\AreaId;

final readonly class DayCoverageIntervals
{
    /**
     * @param list<array{start: int, end: int}>                $facilityIntervals
     * @param array<string, list<array{start: int, end: int}>> $areaIntervalsById
     */
    public function __construct(
        public array $facilityIntervals = [],
        public array $areaIntervalsById = [],
    ) {
    }

    /**
     * @return list<array{start: int, end: int}>
     */
    public function intervalsForScope(?AreaId $areaId): array
    {
        if ($areaId === null) {
            return $this->facilityIntervals;
        }

        return $this->areaIntervalsById[$areaId->toString()] ?? [];
    }

    public function isEmpty(): bool
    {
        return $this->facilityIntervals === [] && $this->areaIntervalsById === [];
    }
}
