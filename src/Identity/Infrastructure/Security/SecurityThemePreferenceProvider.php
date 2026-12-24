<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\ThemePreferenceProviderInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ThemePreference;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class SecurityThemePreferenceProvider implements ThemePreferenceProviderInterface
{
    public function __construct(
        private Security $security,
        private RequestStack $requestStack,
    ) {
    }

    public function resolveActiveTheme(): ThemePreference
    {
        $request = $this->requestStack->getCurrentRequest();

        // Shared Kiosk-PIN punch sessions stay device-local (cookie or System fallback)
        if ($request !== null && $this->isKioskPunchOnlySession($request)) {
            return $this->resolveFromCookie($request);
        }

        try {
            $user = $this->security->getUser();
            if ($user instanceof UserEntity) {
                return $user->getThemePreference();
            }
        } catch (\Throwable) {
            // Fall back safely to cookie/system when security or DB is unavailable (e.g. /deploy, /setup, error pages)
        }

        return $this->resolveFromCookie($request);
    }

    private function isKioskPunchOnlySession(Request $request): bool
    {
        try {
            if (!$request->hasSession()) {
                return false;
            }

            $kioskFacilityId = $request->getSession()->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);

            return is_string($kioskFacilityId) && trim($kioskFacilityId) !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveFromCookie(?Request $request): ThemePreference
    {
        if ($request === null) {
            return ThemePreference::System;
        }

        $cookieValue = $request->cookies->get(ThemePreference::COOKIE_NAME);

        return ThemePreference::fromNullableString(is_string($cookieValue) ? $cookieValue : null);
    }
}
