<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

final readonly class StaffAccountOnboardingContext
{
    /**
     * @param list<array{value: string, label: string}> $allowedRoles
     */
    public function __construct(
        public bool $canCreateAccount,
        public array $allowedRoles,
        public ?string $carrierShortCode,
        public string $carrierDomainSuffix,
        public string $fallbackLocalDomain,
    ) {
    }

    public static function disallowed(): self
    {
        return new self(
            canCreateAccount: false,
            allowedRoles: [],
            carrierShortCode: null,
            carrierDomainSuffix: 'de',
            fallbackLocalDomain: 'einrichtung.local',
        );
    }
}
