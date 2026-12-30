<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

enum ClockTargetSource: string
{
    case PlannedShift = 'planned_shift';
    case Flextime = 'flextime';
    case ContractFallback = 'contract_fallback';
    case ExtraDayOvertime = 'extra_day_overtime';
    case FreeDay = 'free_day';

    public function metricLabel(): string
    {
        return match ($this) {
            self::PlannedShift => 'Geplanter Dienst',
            self::Flextime => 'Gleitzeit',
            self::ContractFallback => 'Vertrags-Soll',
            self::ExtraDayOvertime => 'Zusatztag',
            self::FreeDay => 'Dienstfrei',
        };
    }
}
