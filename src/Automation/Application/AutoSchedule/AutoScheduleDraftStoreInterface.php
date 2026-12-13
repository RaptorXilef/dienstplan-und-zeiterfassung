<?php

declare(strict_types=1);

namespace App\Automation\Application\AutoSchedule;

use App\SharedKernel\Domain\FacilityId;

interface AutoScheduleDraftStoreInterface
{
    public function save(StoredAutoScheduleDraft $draft): void;

    public function load(FacilityId $facilityId, int $planningYear, string $draftId): ?StoredAutoScheduleDraft;

    public function loadLatest(FacilityId $facilityId, int $planningYear): ?StoredAutoScheduleDraft;

    public function delete(FacilityId $facilityId, int $planningYear, string $draftId): void;
}
