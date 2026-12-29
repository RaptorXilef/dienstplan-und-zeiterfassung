<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\IdleTimeoutClockInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\KioskSessionRestrictionSubscriber;
use App\Identity\Infrastructure\Security\SessionIdleTimeoutSubscriber;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class SessionIdleTimeoutController extends AbstractController
{
    public function __construct(
        private readonly IdleTimeoutClockInterface $idleTimeoutClock,
        private readonly SystemIdleTimeoutSettingsProviderInterface $settingsProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[Route('/session/idle-status', name: 'app_session_idle_status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof UserEntity || !$request->hasSession()) {
            return $this->expiredResponse($this->urlGenerator->generate('app_login', ['reason' => 'timeout']), SessionIdleTimeoutSubscriber::EXPIRED_MESSAGE);
        }

        $session = $request->getSession();
        if ($session->has(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID)) {
            return $this->forbiddenResponse(KioskSessionRestrictionSubscriber::FORBIDDEN_MESSAGE);
        }

        $settings = $this->settingsProvider->getSettings();
        $effectiveTimeout = IdleTimeoutPolicy::resolveEffectiveNormalTimeout($user->getIdleTimeoutSeconds(), $settings);
        $effectiveWarning = IdleTimeoutPolicy::resolveEffectiveWarning($user->getIdleWarningSeconds(), $effectiveTimeout, $settings);

        $nowTimestamp = $this->idleTimeoutClock->nowTimestamp();
        $storedExpiresAt = $session->get(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT);
        if (!is_int($storedExpiresAt)) {
            $storedExpiresAt = $nowTimestamp + $effectiveTimeout;
            $session->set(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT, $storedExpiresAt);
        }

        if ($nowTimestamp >= $storedExpiresAt) {
            $redirectUrl = $this->resolveNormalRedirectUrl($session->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID));
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            return $this->expiredResponse($redirectUrl, SessionIdleTimeoutSubscriber::EXPIRED_MESSAGE);
        }

        return $this->activeResponse(
            expiresAtTimestamp: $storedExpiresAt,
            nowTimestamp: $nowTimestamp,
            timeoutSeconds: $effectiveTimeout,
            warningSeconds: $effectiveWarning,
        );
    }

    #[Route('/session/keepalive', name: 'app_session_keepalive', methods: ['POST'])]
    public function keepalive(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof UserEntity || !$request->hasSession()) {
            return $this->expiredResponse($this->urlGenerator->generate('app_login', ['reason' => 'timeout']), SessionIdleTimeoutSubscriber::EXPIRED_MESSAGE);
        }

        $session = $request->getSession();
        if ($session->has(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID)) {
            return $this->forbiddenResponse(KioskSessionRestrictionSubscriber::FORBIDDEN_MESSAGE);
        }

        $csrfToken = $this->extractCsrfToken($request);
        if (!$this->isCsrfTokenValid('session_keepalive', $csrfToken)) {
            return $this->forbiddenResponse('Ungueltiges CSRF-Token.');
        }

        $settings = $this->settingsProvider->getSettings();
        $effectiveTimeout = IdleTimeoutPolicy::resolveEffectiveNormalTimeout($user->getIdleTimeoutSeconds(), $settings);
        $effectiveWarning = IdleTimeoutPolicy::resolveEffectiveWarning($user->getIdleWarningSeconds(), $effectiveTimeout, $settings);

        $nowTimestamp = $this->idleTimeoutClock->nowTimestamp();
        $storedExpiresAt = $session->get(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT);
        if (is_int($storedExpiresAt) && $nowTimestamp >= $storedExpiresAt) {
            $redirectUrl = $this->resolveNormalRedirectUrl($session->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID));
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            return $this->expiredResponse($redirectUrl, SessionIdleTimeoutSubscriber::EXPIRED_MESSAGE);
        }

        $newExpiresAt = $nowTimestamp + $effectiveTimeout;
        $session->set(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT, $newExpiresAt);

        return $this->activeResponse(
            expiresAtTimestamp: $newExpiresAt,
            nowTimestamp: $nowTimestamp,
            timeoutSeconds: $effectiveTimeout,
            warningSeconds: $effectiveWarning,
        );
    }

    #[Route('/kiosk/{facilityId}/session/idle-status', name: 'app_kiosk_session_idle_status', methods: ['GET'])]
    public function kioskStatus(string $facilityId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        if ($parsedFacilityId === null) {
            return $this->forbiddenResponse('Ungueltige Einrichtungs-ID.');
        }

        $facilityIdStr = $parsedFacilityId->toString();
        $kioskRedirectUrl = $this->urlGenerator->generate('app_kiosk_login', [
            'facilityId' => $facilityIdStr,
            'reason' => 'timeout',
        ]);

        $user = $this->getUser();
        if (!$user instanceof UserEntity || !$request->hasSession()) {
            return $this->expiredResponse($kioskRedirectUrl, KioskSessionRestrictionSubscriber::IDLE_EXPIRED_MESSAGE);
        }

        $session = $request->getSession();
        $sessionKioskFacilityId = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        if (!is_string($sessionKioskFacilityId) || $sessionKioskFacilityId !== $facilityIdStr) {
            return $this->forbiddenResponse('Kein aktiver Kiosk-PIN-Modus fuer diese Einrichtung.');
        }

        $settings = $this->settingsProvider->getSettings();
        $facilitySummary = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $effectiveTimeout = IdleTimeoutPolicy::resolveEffectiveKioskTimeout(
            $facilitySummary?->kioskIdleTimeoutSecondsOverride,
            $settings,
        );
        $effectiveWarning = IdleTimeoutPolicy::resolveEffectiveWarning(
            $user->getIdleWarningSeconds(),
            $effectiveTimeout,
            $settings,
            isKiosk: true,
        );

        $nowTimestamp = $this->idleTimeoutClock->nowTimestamp();
        $storedExpiresAt = $session->get(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT);
        if (!is_int($storedExpiresAt)) {
            $storedExpiresAt = $nowTimestamp + $effectiveTimeout;
            $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, $storedExpiresAt);
        }

        if ($nowTimestamp >= $storedExpiresAt) {
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            return $this->expiredResponse($kioskRedirectUrl, KioskSessionRestrictionSubscriber::IDLE_EXPIRED_MESSAGE);
        }

        return $this->activeResponse(
            expiresAtTimestamp: $storedExpiresAt,
            nowTimestamp: $nowTimestamp,
            timeoutSeconds: $effectiveTimeout,
            warningSeconds: $effectiveWarning,
        );
    }

    #[Route('/kiosk/{facilityId}/session/keepalive', name: 'app_kiosk_session_keepalive', methods: ['POST'])]
    public function kioskKeepalive(string $facilityId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        if ($parsedFacilityId === null) {
            return $this->forbiddenResponse('Ungueltige Einrichtungs-ID.');
        }

        $facilityIdStr = $parsedFacilityId->toString();
        $kioskRedirectUrl = $this->urlGenerator->generate('app_kiosk_login', [
            'facilityId' => $facilityIdStr,
            'reason' => 'timeout',
        ]);

        $user = $this->getUser();
        if (!$user instanceof UserEntity || !$request->hasSession()) {
            return $this->expiredResponse($kioskRedirectUrl, KioskSessionRestrictionSubscriber::IDLE_EXPIRED_MESSAGE);
        }

        $session = $request->getSession();
        $sessionKioskFacilityId = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        if (!is_string($sessionKioskFacilityId) || $sessionKioskFacilityId !== $facilityIdStr) {
            return $this->forbiddenResponse('Kein aktiver Kiosk-PIN-Modus fuer diese Einrichtung.');
        }

        $csrfToken = $this->extractCsrfToken($request);
        if (!$this->isCsrfTokenValid('kiosk_session_keepalive_'.$facilityIdStr, $csrfToken)) {
            return $this->forbiddenResponse('Ungueltiges CSRF-Token.');
        }

        $settings = $this->settingsProvider->getSettings();
        $facilitySummary = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $effectiveTimeout = IdleTimeoutPolicy::resolveEffectiveKioskTimeout(
            $facilitySummary?->kioskIdleTimeoutSecondsOverride,
            $settings,
        );
        $effectiveWarning = IdleTimeoutPolicy::resolveEffectiveWarning(
            $user->getIdleWarningSeconds(),
            $effectiveTimeout,
            $settings,
            isKiosk: true,
        );

        $nowTimestamp = $this->idleTimeoutClock->nowTimestamp();
        $storedExpiresAt = $session->get(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT);
        if (is_int($storedExpiresAt) && $nowTimestamp >= $storedExpiresAt) {
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            return $this->expiredResponse($kioskRedirectUrl, KioskSessionRestrictionSubscriber::IDLE_EXPIRED_MESSAGE);
        }

        $newExpiresAt = $nowTimestamp + $effectiveTimeout;
        $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $nowTimestamp);
        $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, $newExpiresAt);

        return $this->activeResponse(
            expiresAtTimestamp: $newExpiresAt,
            nowTimestamp: $nowTimestamp,
            timeoutSeconds: $effectiveTimeout,
            warningSeconds: $effectiveWarning,
        );
    }

    private function activeResponse(
        int $expiresAtTimestamp,
        int $nowTimestamp,
        int $timeoutSeconds,
        int $warningSeconds,
    ): JsonResponse {
        $response = new JsonResponse([
            'authenticated' => true,
            'expiresAtMs' => $expiresAtTimestamp * 1000,
            'serverNowMs' => $nowTimestamp * 1000,
            'remainingSeconds' => max(0, $expiresAtTimestamp - $nowTimestamp),
            'timeoutSeconds' => $timeoutSeconds,
            'warningSeconds' => $warningSeconds,
        ], Response::HTTP_OK);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function expiredResponse(string $redirectUrl, string $message): JsonResponse
    {
        $response = new JsonResponse([
            'authenticated' => false,
            'expired' => true,
            'redirectUrl' => $redirectUrl,
            'error' => $message,
            'redirect' => $redirectUrl,
        ], Response::HTTP_UNAUTHORIZED);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function forbiddenResponse(string $message): JsonResponse
    {
        $response = new JsonResponse([
            'error' => $message,
        ], Response::HTTP_FORBIDDEN);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function extractCsrfToken(Request $request): string
    {
        $headerToken = trim((string) $request->headers->get('X-CSRF-Token', ''));
        if ($headerToken !== '') {
            return $headerToken;
        }

        $formToken = trim($request->request->getString('_token'));
        if ($formToken !== '') {
            return $formToken;
        }

        $rawContent = trim($request->getContent());
        if ($rawContent !== '' && str_starts_with($rawContent, '{')) {
            $decoded = json_decode($rawContent, true);
            if (is_array($decoded) && isset($decoded['_token']) && is_string($decoded['_token'])) {
                return trim($decoded['_token']);
            }
        }

        return '';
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

    private function parseFacilityId(string $facilityId): ?FacilityId
    {
        try {
            return FacilityId::fromString($facilityId);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
