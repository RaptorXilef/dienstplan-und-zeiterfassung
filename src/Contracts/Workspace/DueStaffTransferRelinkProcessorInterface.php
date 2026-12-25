<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

interface DueStaffTransferRelinkProcessorInterface
{
    public function processDueRelinks(\DateTimeImmutable $asOfDate): int;
}
