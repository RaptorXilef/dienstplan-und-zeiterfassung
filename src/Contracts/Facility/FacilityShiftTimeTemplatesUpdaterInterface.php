<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\SharedKernel\Domain\FacilityId;

interface FacilityShiftTimeTemplatesUpdaterInterface
{
    /**
     * @param list<ShiftTimeTemplateRecord> $templates
     */
    public function replaceTemplates(FacilityId $facilityId, array $templates): void;
}
