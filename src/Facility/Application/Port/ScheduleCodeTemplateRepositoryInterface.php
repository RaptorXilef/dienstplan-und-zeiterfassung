<?php

declare(strict_types=1);

namespace App\Facility\Application\Port;

use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface ScheduleCodeTemplateRepositoryInterface
{
    public function findById(string $id): ?ScheduleCodeTemplateEntity;

    /**
     * @return list<ScheduleCodeTemplateEntity>
     */
    public function findByCarrierId(CarrierId $carrierId): array;

    /**
     * @return list<ScheduleCodeTemplateEntity>
     */
    public function findByFacilityId(FacilityId $facilityId): array;

    public function save(ScheduleCodeTemplateEntity $template): void;

    public function remove(ScheduleCodeTemplateEntity $template): void;
}
