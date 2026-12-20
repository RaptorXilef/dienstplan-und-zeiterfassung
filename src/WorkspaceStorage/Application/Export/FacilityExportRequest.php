<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\Export;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use App\SharedKernel\Domain\StaffId;

final readonly class FacilityExportRequest
{
    /**
     * @param list<int> $selectedYears
     */
    public function __construct(
        public FacilityId $facilityId,
        public FacilityExportMode $mode,
        public array $selectedYears = [],
        public bool $allYears = true,
        public ?StaffId $staffId = null,
        public ?string $fromDateIso = null,
        public ?string $toDateIso = null,
        public ?string $oneTimePassword = null,
        public ?string $oneTimePasswordConfirmation = null,
    ) {
    }
}
