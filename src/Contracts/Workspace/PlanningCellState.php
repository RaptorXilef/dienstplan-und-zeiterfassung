<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

/**
 * Per-day cell planning state in the shift schedule draft:
 * - auto: filled by auto-scheduler (or empty cell available for auto-planning); may be re-rolled or replaced.
 * - manual: typed or edited by hand by a planner; strictly protected from auto-planning overwrites.
 * - pinned: explicitly pinned by a planner via Pin-Brush or bulk pin; strictly protected from auto-planning overwrites.
 */
enum PlanningCellState: string
{
    case Auto = 'auto';
    case Manual = 'manual';
    case Pinned = 'pinned';

    public function isProtectedFromAutoSchedule(): bool
    {
        return $this === self::Manual || $this === self::Pinned;
    }
}
