<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

enum FunctionOverviewScope: string
{
    case Facility = 'facility';
    case Regional = 'regional';
    case Carrier = 'carrier';
}
