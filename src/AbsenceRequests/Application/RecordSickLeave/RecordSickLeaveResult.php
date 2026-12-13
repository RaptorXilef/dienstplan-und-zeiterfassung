<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RecordSickLeave;

use App\Contracts\Facility\FacilityStorageMode;

final readonly class RecordSickLeaveResult
{
    public function __construct(
        public int $affectedWorkdaysCount,
        public ?string $savedRecordId,
        public FacilityStorageMode $storageMode,
    ) {
    }
}
