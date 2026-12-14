<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum KitaAdditionalRole: string
{
    case Ersthelfer = 'ersthelfer';
    case Brandschutzhelfer = 'brandschutzhelfer';
    case Praxisanleiter = 'praxisanleiter';
    case KinderschutzfachkraftInsofa = 'kinderschutzfachkraft_insofa';
    case Sicherheitsbeauftragter = 'sicherheitsbeauftragter';

    public function label(): string
    {
        return match ($this) {
            self::Ersthelfer => 'Ersthelfer',
            self::Brandschutzhelfer => 'Brandschutzhelfer',
            self::Praxisanleiter => 'Praxisanleiter',
            self::KinderschutzfachkraftInsofa => 'Kinderschutzfachkraft (InsOfa)',
            self::Sicherheitsbeauftragter => 'Sicherheitsbeauftragter',
        };
    }
}
