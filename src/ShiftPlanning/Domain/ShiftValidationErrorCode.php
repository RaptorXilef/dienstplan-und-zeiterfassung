<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

enum ShiftValidationErrorCode: string
{
    case UnknownEmployee = 'unknown_employee';
    case MissingEmployeeName = 'missing_employee_name';
    case IncompleteTimePair = 'incomplete_time_pair';
    case EndBeforeStart = 'end_before_start';
    case StartEqualsEnd = 'start_equals_end';
    case SecondShiftOverlapsFirst = 'second_shift_overlaps_first';
    case RestPeriodViolation = 'rest_period_violation';
}
