<?php

declare(strict_types=1);

namespace App\Automation\Domain;

use App\Contracts\Workspace\WorkspaceSnapshot;

final readonly class AutomationApplyResult
{
    public function __construct(
        public WorkspaceSnapshot $snapshot,
        public AutomationApplySummary $summary,
    ) {
    }
}
