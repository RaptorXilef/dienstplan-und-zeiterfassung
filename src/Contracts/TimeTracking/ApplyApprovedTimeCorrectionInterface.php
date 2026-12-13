<?php

declare(strict_types=1);

namespace App\Contracts\TimeTracking;

interface ApplyApprovedTimeCorrectionInterface
{
    /**
     * Applies an employee-requested, manager-approved work-time correction to TimeTracking,
     * appends an immutable revision entry, and marks the resulting record as confirmed by the employee.
     */
    public function applyApprovedCorrection(ApprovedTimeCorrectionInput $input): void;
}
