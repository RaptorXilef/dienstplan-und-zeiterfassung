<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

interface FacilityTypeDirectoryInterface
{
    /**
     * @return list<FacilityTypeSummary>
     */
    public function listAll(): array;

    public function findByCode(string $code): ?FacilityTypeSummary;

    public function getDefault(): FacilityTypeSummary;

    public function resolveLabel(string $code): string;
}
