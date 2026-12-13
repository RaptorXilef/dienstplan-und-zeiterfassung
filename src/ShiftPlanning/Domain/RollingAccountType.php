<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

enum RollingAccountType: string
{
    case Vacation = 'vacation';
    case Azv = 'azv';
    case Regeneration = 'regeneration';
}
