<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\RecordSickLeave;

final readonly class RecordSickLeaveResult
{
    public function __construct(
        public int $affectedWorkdaysCount,
        public string $savedRecordId,
    ) {
    }
}
