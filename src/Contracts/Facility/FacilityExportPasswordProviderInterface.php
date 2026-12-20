<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

use App\SharedKernel\Domain\FacilityId;

interface FacilityExportPasswordProviderInterface
{
    public function getEncryptedPasswords(FacilityId $facilityId): FacilityEncryptedExportPasswords;
}
