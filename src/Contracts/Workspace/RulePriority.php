<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum RulePriority: string
{
    case Must = 'must';
    case Should = 'should';

    public function shortLabel(): string
    {
        return match ($this) {
            self::Must => 'Muss',
            self::Should => 'Soll/Kann',
        };
    }

    public function fullLabel(): string
    {
        return match ($this) {
            self::Must => 'Muss - Harte Grenze',
            self::Should => 'Soll/Kann - Wunsch/Richtwert',
        };
    }
}
