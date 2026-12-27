<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\Contracts\Workspace\RuleTemplateRecord;
use App\SharedKernel\Domain\FacilityId;

interface FacilityRuleTemplatesUpdaterInterface
{
    /**
     * @param list<RuleTemplateRecord> $templates
     */
    public function replaceTemplates(FacilityId $facilityId, array $templates): void;
}
