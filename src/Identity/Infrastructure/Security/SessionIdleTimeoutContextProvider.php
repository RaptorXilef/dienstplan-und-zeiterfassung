<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\IdleTimeoutClockInterface;
use App\Contracts\Security\IdleTimeoutContextProviderInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\IdleTimeoutViewContext;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final readonly class SessionIdleTimeoutContextProvider implements IdleTimeoutContextProviderInterface
{
    public function __construct(
        private RequestStack $requestStack,
        private Security $security,
        private SystemIdleTimeoutSettingsProviderInterface $settingsProvider,
        private FacilityDirectoryInterface $facilityDirectory,
        private IdleTimeoutClockInterface $idleTimeoutClock,
        private UrlGeneratorInterface $urlGenerator,
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    public function getCurrentContext(): ?IdleTimeoutViewContext
    {
        $user = $this->security->getUser();
        if (!$user instanceof UserEntity) {
            return null;
        }

        $request = $this->requestStack->getCurrentRequest();
        if ($request === null || !$request->hasSession()) {
            return null;
        }

        $session = $request->getSession();
        $settings = $this->settingsProvider->getSettings();
        $nowTimestamp = $this->idleTimeoutClock->nowTimestamp();

        $kioskFacilityIdRaw = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        if (is_string($kioskFacilityIdRaw) && trim($kioskFacilityIdRaw) !== '') {
            try {
                $parsedFacilityId = FacilityId::fromString(trim($kioskFacilityIdRaw));
                $facilityIdStr = $parsedFacilityId->toString();
                $facilitySummary = $this->facilityDirectory->findSummaryById($parsedFacilityId);
                $timeoutSeconds = IdleTimeoutPolicy::resolveEffectiveKioskTimeout(
                    $facilitySummary?->kioskIdleTimeoutSecondsOverride,
                    $settings,
                );
                $warningSeconds = IdleTimeoutPolicy::resolveEffectiveWarning(
                    $user->getIdleWarningSeconds(),
                    $timeoutSeconds,
                    $settings,
                    isKiosk: true,
                );

                $storedExpiresAt = $session->get(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT);
                $expiresAt = is_int($storedExpiresAt) ? $storedExpiresAt : ($nowTimestamp + $timeoutSeconds);

                return new IdleTimeoutViewContext(
                    scope: 'kiosk',
                    facilityId: $facilityIdStr,
                    statusUrl: $this->urlGenerator->generate('app_kiosk_session_idle_status', ['facilityId' => $facilityIdStr]),
                    keepaliveUrl: $this->urlGenerator->generate('app_kiosk_session_keepalive', ['facilityId' => $facilityIdStr]),
                    keepaliveCsrfToken: $this->csrfTokenManager->getToken('kiosk_session_keepalive_'.$facilityIdStr)->getValue(),
                    logoutUrl: $this->urlGenerator->generate('app_kiosk_logout', ['facilityId' => $facilityIdStr]),
                    logoutCsrfFieldName: '_token',
                    logoutCsrfToken: $this->csrfTokenManager->getToken('kiosk_logout_'.$facilityIdStr)->getValue(),
                    redirectUrl: $this->urlGenerator->generate('app_kiosk_login', [
                        'facilityId' => $facilityIdStr,
                        'reason' => 'timeout',
                    ]),
                    expiresAtMs: $expiresAt * 1000,
                    serverNowMs: $nowTimestamp * 1000,
                    timeoutSeconds: $timeoutSeconds,
                    warningSeconds: $warningSeconds,
                );
            } catch (\InvalidArgumentException) {
                // Fall back to normal session context if session value is malformed
            }
        }

        $timeoutSeconds = IdleTimeoutPolicy::resolveEffectiveNormalTimeout($user->getIdleTimeoutSeconds(), $settings);
        $warningSeconds = IdleTimeoutPolicy::resolveEffectiveWarning(
            $user->getIdleWarningSeconds(),
            $timeoutSeconds,
            $settings,
        );

        $storedExpiresAt = $session->get(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT);
        $expiresAt = is_int($storedExpiresAt) ? $storedExpiresAt : ($nowTimestamp + $timeoutSeconds);

        $redirectUrl = $this->resolveNormalRedirectUrl($session->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID));

        return new IdleTimeoutViewContext(
            scope: 'normal',
            facilityId: null,
            statusUrl: $this->urlGenerator->generate('app_session_idle_status'),
            keepaliveUrl: $this->urlGenerator->generate('app_session_keepalive'),
            keepaliveCsrfToken: $this->csrfTokenManager->getToken('session_keepalive')->getValue(),
            logoutUrl: $this->urlGenerator->generate('app_logout'),
            logoutCsrfFieldName: '_csrf_token',
            logoutCsrfToken: $this->csrfTokenManager->getToken('logout')->getValue(),
            redirectUrl: $redirectUrl,
            expiresAtMs: $expiresAt * 1000,
            serverNowMs: $nowTimestamp * 1000,
            timeoutSeconds: $timeoutSeconds,
            warningSeconds: $warningSeconds,
        );
    }

    private function resolveNormalRedirectUrl(mixed $originFacilityId): string
    {
        if (is_string($originFacilityId) && trim($originFacilityId) !== '') {
            try {
                $parsedFacilityId = FacilityId::fromString(trim($originFacilityId));

                return $this->urlGenerator->generate('app_kiosk_login', [
                    'facilityId' => $parsedFacilityId->toString(),
                    'reason' => 'timeout',
                ]);
            } catch (\InvalidArgumentException) {
                // Fall back to /login?reason=timeout
            }
        }

        return $this->urlGenerator->generate('app_login', ['reason' => 'timeout']);
    }
}
