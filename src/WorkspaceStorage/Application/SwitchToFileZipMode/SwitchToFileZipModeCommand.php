<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\SwitchToFileZipMode;

use App\SharedKernel\Domain\FacilityId;

final readonly class SwitchToFileZipModeCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public bool $purgeDatabaseData = false,
    ) {
    }
}
