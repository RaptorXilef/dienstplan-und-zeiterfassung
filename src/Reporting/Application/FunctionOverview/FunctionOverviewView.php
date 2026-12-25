<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

final readonly class FunctionOverviewView
{
    /**
     * @param list<FacilityFilterOptionView>  $availableFacilities
     * @param list<string>                    $selectedFacilityIds
     * @param list<FunctionOptionView>        $availableFunctions
     * @param list<string>                    $selectedFunctionCodes
     * @param list<FunctionOverviewGroupView> $groups
     */
    public function __construct(
        public FunctionOverviewScope $scope,
        public string $title,
        public string $subtitle,
        public ?string $facilityId,
        public ?string $facilityName,
        public ?string $carrierId,
        public ?string $carrierName,
        public string $asOfDateGerman,
        public int $planningYear,
        public bool $showsFacilityColumn,
        public bool $showsFacilityFilter,
        public bool $showPhotos,
        public bool $filterSubmitted,
        public array $availableFacilities,
        public array $selectedFacilityIds,
        public array $availableFunctions,
        public array $selectedFunctionCodes,
        public array $groups,
        public int $totalMatchedAssignments,
        public int $scopedFacilityCount,
        public int $activeFacilityCount,
        public bool $isPlanerAreaScoped,
    ) {
    }
}
