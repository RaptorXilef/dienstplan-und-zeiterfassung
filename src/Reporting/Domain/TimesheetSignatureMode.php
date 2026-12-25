<?php

declare(strict_types=1);

namespace App\Reporting\Domain;

enum TimesheetSignatureMode: string
{
    case TypedName = 'typed_name';
    case DrawnCanvas = 'drawn_canvas';

    public function label(): string
    {
        return match ($this) {
            self::TypedName => 'Bestaetigung mit Namenszug',
            self::DrawnCanvas => 'Gezeichnete Unterschrift (Canvas)',
        };
    }
}
