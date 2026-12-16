<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

interface FacilityDirectoryInterface
{
    public function findSummaryById(FacilityId $facilityId): ?FacilitySummary;

    public function findByKioskCode(string $code): ?FacilitySummary;

    /**
     * @return list<FacilitySummary>
     */
    public function findAllSummaries(): array;

    /**
     * @return list<FacilitySummary>
     */
    public function findSummariesByCarrierId(CarrierId $carrierId): array;

    /**
     * @return list<FacilityAreaSummary>
     */
    public function findAreasByFacilityId(FacilityId $facilityId): array;
}
