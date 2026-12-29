<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum InactivePeriodType: string
{
    case Elternzeit = 'elternzeit';
    case Mutterschutz = 'mutterschutz';
    case Beschaeftigungsverbot = 'beschaeftigungsverbot';
    case Deaktiviert = 'deaktiviert';

    /**
     * Manual inactive periods selectable in the staff form.
     * System-managed deactivation periods are handled exclusively via active/inactive toggles.
     *
     * @return list<self>
     */
    public static function selectableForForm(): array
    {
        return [
            self::Elternzeit,
            self::Mutterschutz,
            self::Beschaeftigungsverbot,
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::Elternzeit => 'Elternzeit',
            self::Mutterschutz => 'Mutterschutz',
            self::Beschaeftigungsverbot => 'Beschaeftigungsverbot',
            self::Deaktiviert => 'Inaktiv',
        };
    }

    public function isConfidential(): bool
    {
        return match ($this) {
            self::Mutterschutz,
            self::Beschaeftigungsverbot => true,
            self::Elternzeit,
            self::Deaktiviert => false,
        };
    }
}
