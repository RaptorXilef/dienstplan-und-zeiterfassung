<?php

declare(strict_types=1);

namespace App\Facility\Application\UpdateRuleTemplates;

use App\Contracts\Facility\FacilityRuleTemplatesUpdaterInterface;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class FacilityRuleTemplatesUpdater implements FacilityRuleTemplatesUpdaterInterface
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
    ) {
    }

    /**
     * @param list<RuleTemplateRecord> $templates
     */
    public function replaceTemplates(FacilityId $facilityId, array $templates): void
    {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($facilityId);
        }

        $facility->replaceRuleTemplates($templates);
        $this->facilityRepository->save($facility);
    }
}
