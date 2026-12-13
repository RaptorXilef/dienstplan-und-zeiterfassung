<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\Port;

use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\SharedKernel\Domain\FacilityId;

interface AbsenceQuotaRuleRepositoryInterface
{
    public function findById(string $id): ?AbsenceQuotaRuleEntity;

    /**
     * @return list<AbsenceQuotaRuleEntity>
     */
    public function findByFacility(FacilityId $facilityId): array;

    public function save(AbsenceQuotaRuleEntity $rule): void;

    public function delete(AbsenceQuotaRuleEntity $rule): void;
}
