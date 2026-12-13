<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

enum BreakCalculationMode: string
{
    case MinuteExact = 'minute_exact';
    case FullDeduction = 'full_deduction';
}
