<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Contracts\Facility\TenantMailFallbackPolicyUpdaterInterface;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class DoctrineTenantMailFallbackPolicyUpdater implements TenantMailFallbackPolicyUpdaterInterface
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
        private FacilityRepositoryInterface $facilityRepository,
        private ClockInterface $clock,
    ) {
    }

    public function updateCarrierSystemMailFallback(CarrierId $carrierId, bool $allowed): bool
    {
        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            return false;
        }

        $carrier->setSystemMailFallbackAllowed($allowed, $this->clock->now());
        $this->carrierRepository->save($carrier);

        return true;
    }

    public function updateStandaloneFacilitySystemMailFallback(FacilityId $facilityId, bool $allowed): bool
    {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null || $facility->getCarrierId() !== null) {
            return false;
        }

        $facility->setSystemMailFallbackAllowed($allowed, $this->clock->now());
        $this->facilityRepository->save($facility);

        return true;
    }
}
