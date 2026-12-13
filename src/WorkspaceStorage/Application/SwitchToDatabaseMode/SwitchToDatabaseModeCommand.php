<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\SwitchToDatabaseMode;

use App\SharedKernel\Domain\FacilityId;

final readonly class SwitchToDatabaseModeCommand
{
    public function __construct(
        public FacilityId $facilityId,
        public ?string $uploadedZipBinary = null,
        public bool $allowFacilityRebind = false,
    ) {
    }
}
