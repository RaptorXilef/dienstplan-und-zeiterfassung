<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

final readonly class FacilityEncryptedExportPasswords
{
    public function __construct(
        public ?string $facilityEncrypted = null,
        public ?string $carrierEncrypted = null,
    ) {
    }
}
