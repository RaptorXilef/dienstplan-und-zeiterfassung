<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

enum WeekCellDiffKind: string
{
    case Draft = 'draft';
    case Changed = 'changed';

    public function tooltip(): string
    {
        return match ($this) {
            self::Draft => 'Entwurf - noch nicht fuer Mitarbeitende freigegeben',
            self::Changed => 'Unveroeffentlichte Aenderung gegenueber dem freigegebenen Stand',
        };
    }
}
