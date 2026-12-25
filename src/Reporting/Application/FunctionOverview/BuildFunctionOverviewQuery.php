<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;

final readonly class BuildFunctionOverviewQuery
{
    /**
     * @param list<string> $requestedFunctionCodes
     * @param list<string> $requestedFacilityIds
     */
    public function __construct(
        public FunctionOverviewScope $scope,
        public AuthenticatedActorInterface $actor,
        public ?FacilityId $facilityId = null,
        public ?CarrierId $carrierId = null,
        public array $requestedFunctionCodes = [],
        public bool $filterSubmitted = false,
        public array $requestedFacilityIds = [],
        public bool $showPhotos = false,
        public bool $includeAvatarDataUris = false,
    ) {
    }
}
