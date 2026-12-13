<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;

enum AbsenceRequestType: string
{
    case Urlaub = 'urlaub';
    case Azv = 'azv';
    case Regenerationstag = 'regenerationstag';
    case OvertimeReductionDay = 'overtime_reduction_day';
    case OvertimeReductionHourly = 'overtime_reduction_hourly';

    public function label(): string
    {
        return match ($this) {
            self::Urlaub => 'Urlaub',
            self::Azv => 'AZV',
            self::Regenerationstag => 'Regenerationstag (RT)',
            self::OvertimeReductionDay => 'Mehrzeitabbau (ganztags)',
            self::OvertimeReductionHourly => 'Mehrzeitabbau (stundenweise)',
        };
    }

    public function canonicalDayNote(): string
    {
        return match ($this) {
            self::Urlaub => 'Urlaub',
            self::Azv => 'AZV',
            self::Regenerationstag => 'Regenerationstag',
            self::OvertimeReductionDay, self::OvertimeReductionHourly => 'Mehrzeit',
        };
    }

    public function badgeCategory(): string
    {
        return match ($this) {
            self::Urlaub => ApprovedAbsenceBadge::CATEGORY_VACATION,
            self::Azv => ApprovedAbsenceBadge::CATEGORY_AZV,
            self::Regenerationstag => ApprovedAbsenceBadge::CATEGORY_RT,
            self::OvertimeReductionDay, self::OvertimeReductionHourly => ApprovedAbsenceBadge::CATEGORY_OVERTIME_REDUCTION,
        };
    }

    public function isHourly(): bool
    {
        return $this === self::OvertimeReductionHourly;
    }
}
