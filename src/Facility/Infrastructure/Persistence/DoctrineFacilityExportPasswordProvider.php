<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityEncryptedExportPasswords;
use App\Contracts\Facility\FacilityExportPasswordProviderInterface;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class DoctrineFacilityExportPasswordProvider implements FacilityExportPasswordProviderInterface
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private CarrierRepositoryInterface $carrierRepository,
    ) {
    }

    public function getEncryptedPasswords(FacilityId $facilityId): FacilityEncryptedExportPasswords
    {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            return new FacilityEncryptedExportPasswords();
        }

        $carrierId = $facility->getCarrierId();
        $carrier = $carrierId !== null
            ? $this->carrierRepository->findById($carrierId)
            : null;

        return new FacilityEncryptedExportPasswords(
            facilityEncrypted: $facility->getExportZipPasswordEncrypted(),
            carrierEncrypted: $carrier?->getExportZipPasswordEncrypted(),
        );
    }
}
