<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain\ChangeProposal;

enum ShiftChangeProposalType: string
{
    case ShiftSwap = 'shift_swap';
    case SickCoverage = 'sick_coverage';
    case ShiftExtension = 'shift_extension';

    public function label(): string
    {
        return match ($this) {
            self::ShiftSwap => 'Diensttausch',
            self::SickCoverage => 'Krankheitsvertretung',
            self::ShiftExtension => 'Schichtverlaengerung',
        };
    }
}
