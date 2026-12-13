<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Hub;

use App\AbsenceRequests\Domain\SickLeaveType;

final readonly class SickLeaveItemView
{
    public function __construct(
        public string $id,
        public string $staffDisplayName,
        public ?string $areaName,
        public SickLeaveType $sickLeaveType,
        public string $dateRangeLabel,
        public ?string $note,
        public string $createdAtLabel,
    ) {
    }
}
