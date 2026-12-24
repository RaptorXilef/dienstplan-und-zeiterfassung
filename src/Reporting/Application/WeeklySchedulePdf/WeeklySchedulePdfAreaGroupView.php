<?php

declare(strict_types=1);

namespace App\Reporting\Application\WeeklySchedulePdf;

final readonly class WeeklySchedulePdfAreaGroupView
{
    /**
     * @param list<WeeklySchedulePdfRowView> $rows
     */
    public function __construct(
        public ?string $areaId,
        public string $areaName,
        public array $rows,
    ) {
    }
}
