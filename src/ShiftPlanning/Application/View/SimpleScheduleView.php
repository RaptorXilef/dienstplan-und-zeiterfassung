<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

final readonly class SimpleScheduleView
{
    /**
     * @param list<array{id: string, name: string}> $areas
     * @param list<SimpleScheduleGroupView>         $areaGroups
     */
    public function __construct(
        public string $activeAreaName,
        public bool $compactNames,
        public array $areas,
        public array $areaGroups,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->areaGroups === [];
    }
}
