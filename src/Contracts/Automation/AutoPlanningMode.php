<?php

declare(strict_types=1);

namespace App\Contracts\Automation;

enum AutoPlanningMode: string
{
    case Rules = 'rules';
    case Rolling = 'rolling';

    public function label(): string
    {
        return match ($this) {
            self::Rules => 'Nach Regelwerk (Standard)',
            self::Rolling => 'Rollender Dienstplan',
        };
    }
}
