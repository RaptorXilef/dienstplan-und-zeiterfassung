<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig\Navigation;

final readonly class AppShellNavigation
{
    /**
     * @param list<NavGroup>             $groups
     * @param list<FacilitySwitcherItem> $switcherItems
     */
    public function __construct(
        public array $groups = [],
        public ?string $activeFacilityId = null,
        public ?string $activeFacilityName = null,
        public array $switcherItems = [],
        public bool $canSwitchFacilities = false,
        public string $activeSectionTitle = 'Dienstplan & Zeiterfassung',
        public ?string $activeGroupTitle = null,
        public bool $hasAreaRestriction = false,
        public bool $isScheduleRoute = false,
        public bool $isNotificationsActive = false,
        public bool $isSecurityActive = false,
        public bool $isSupportActive = false,
        public ?string $personalFacilityId = null,
        public ?string $personalFacilityName = null,
        public bool $isPersonalFacilityDifferentFromActive = false,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }
}
