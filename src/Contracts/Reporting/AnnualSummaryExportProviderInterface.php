<?php

declare(strict_types=1);

namespace App\Contracts\Reporting;

use App\SharedKernel\Domain\FacilityId;

interface AnnualSummaryExportProviderInterface
{
    /**
     * Returns selectable annual summary periods for a facility (e.g. "2026" or "2025-2026").
     *
     * @return list<array{period_key: string, end_year: int, label: string, start_date: string, end_date: string}>
     */
    public function listAvailablePeriods(FacilityId $facilityId): array;

    /**
     * Builds period-accurate annual summaries for the selected end years using AnnualWorkspaceProjectionService.
     *
     * @param list<int> $endYears
     *
     * @return array<string, array<string, mixed>> Map of periodKey => annual summary payload
     */
    public function buildAnnualSummaries(FacilityId $facilityId, array $endYears): array;
}
