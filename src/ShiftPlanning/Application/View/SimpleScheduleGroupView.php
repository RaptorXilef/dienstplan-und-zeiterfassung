<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

final readonly class SimpleScheduleGroupView
{
    /**
     * @param list<SimpleScheduleRowView> $rows
     */
    public function __construct(
        public ?string $areaId,
        public string $areaName,
        public array $rows,
    ) {
    }
}
