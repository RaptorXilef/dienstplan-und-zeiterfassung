<?php

declare(strict_types=1);

namespace App\Identity\Application\LegalSettings;

use App\Contracts\Security\AuthenticatedActorInterface;

final readonly class UpdateLegalSettingsCommand
{
    public function __construct(
        public AuthenticatedActorInterface $actor,
        public string $organizationName,
        public string $streetAddress,
        public string $postalCodeCity,
        public string $country,
        public string $authorizedRepresentative,
        public string $contactEmail,
        public string $contactPhone,
        public ?string $registryInfo,
        public ?string $dataProtectionOfficerContact,
        public string $hostingProviderName,
        public string $hostingProviderDetails,
        public string $retentionWorkTimeNote,
        public ?string $additionalImpressumNote,
        public ?string $additionalPrivacyNote,
    ) {
    }
}
