<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Domain;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;

enum AbsenceRequestType: string
{
    case Urlaub = 'urlaub';
    case Azv = 'azv';
    case Regenerationstag = 'regenerationstag';
    case Bildungsurlaub = 'bildungsurlaub';
    case OvertimeReductionDay = 'overtime_reduction_day';
    case OvertimeReductionHourly = 'overtime_reduction_hourly';
    case CustomCode = 'custom_code';

    public function label(): string
    {
        return match ($this) {
            self::Urlaub => 'Urlaub',
            self::Azv => 'AZV',
            self::Regenerationstag => 'Regenerationstag (RT)',
            self::Bildungsurlaub => 'Bildungsurlaub (BU)',
            self::OvertimeReductionDay => 'Mehrzeitabbau (ganztags)',
            self::OvertimeReductionHourly => 'Mehrzeitabbau (stundenweise)',
            self::CustomCode => 'Eigene Code-Vorlage',
        };
    }

    public function canonicalDayNote(): string
    {
        return match ($this) {
            self::Urlaub => 'Urlaub',
            self::Azv => 'AZV',
            self::Regenerationstag => 'Regenerationstag',
            self::Bildungsurlaub => 'Bildungsurlaub',
            self::OvertimeReductionDay, self::OvertimeReductionHourly => 'Mehrzeit',
            self::CustomCode => '',
        };
    }

    public function badgeCategory(): string
    {
        return match ($this) {
            self::Urlaub => ApprovedAbsenceBadge::CATEGORY_VACATION,
            self::Azv => ApprovedAbsenceBadge::CATEGORY_AZV,
            self::Regenerationstag => ApprovedAbsenceBadge::CATEGORY_RT,
            self::Bildungsurlaub => ApprovedAbsenceBadge::CATEGORY_BU,
            self::OvertimeReductionDay, self::OvertimeReductionHourly => ApprovedAbsenceBadge::CATEGORY_OVERTIME_REDUCTION,
            self::CustomCode => ApprovedAbsenceBadge::CATEGORY_CUSTOM,
        };
    }

    public function isHourly(): bool
    {
        return $this === self::OvertimeReductionHourly;
    }

    public function isOptionalBuiltIn(): bool
    {
        return match ($this) {
            self::Azv, self::Regenerationstag, self::Bildungsurlaub => true,
            default => false,
        };
    }

    public function isCustomCode(): bool
    {
        return $this === self::CustomCode;
    }
}
