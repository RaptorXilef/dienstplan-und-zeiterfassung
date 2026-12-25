<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Security;

enum ExportPasswordSource: string
{
    case OneTime = 'one_time';
    case FacilityOverride = 'facility_override';
    case CarrierDefault = 'carrier_default';
}
