<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum InactivePeriodType: string
{
    case Elternzeit = 'elternzeit';
    case Mutterschutz = 'mutterschutz';
    case Beschaeftigungsverbot = 'beschaeftigungsverbot';

    public function label(): string
    {
        return match ($this) {
            self::Elternzeit => 'Elternzeit',
            self::Mutterschutz => 'Mutterschutz',
            self::Beschaeftigungsverbot => 'Beschaeftigungsverbot',
        };
    }

    public function isConfidential(): bool
    {
        return match ($this) {
            self::Mutterschutz,
            self::Beschaeftigungsverbot => true,
            self::Elternzeit => false,
        };
    }
}
