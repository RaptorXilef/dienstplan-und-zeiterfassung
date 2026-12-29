<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\IdleTimeoutClockInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Core\Exception\LogoutException;

final readonly class KioskSessionRestrictionSubscriber implements EventSubscriberInterface
{
    public const string IDLE_EXPIRED_MESSAGE = 'Die Kiosk-Stempeluhr-Sitzung wurde nach kurzer Inaktivitaet automatisch abgemeldet.';
    public const string FORBIDDEN_MESSAGE = 'Im Kiosk-PIN-Modus ist ausschliesslich die Stempeluhr (Ein-/Auschecken und Pause) freigegeben.';

    public function __construct(
        private Security $security,
        private TokenStorageInterface $tokenStorage,
        private IdleTimeoutClockInterface $idleTimeoutClock,
        private SystemIdleTimeoutSettingsProviderInterface $settingsProvider,
        private FacilityDirectoryInterface $facilityDirectory,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 7],
            KernelEvents::EXCEPTION => ['onKernelException', 5],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $throwable = $event->getThrowable();
        $request = $event->getRequest();
        $path = $request->getPathInfo();

        if ($this->handleKioskLogoutException($event, $request, $path, $throwable)) {
            return;
        }

        if (!$throwable instanceof AccessDeniedException) {
            return;
        }

        if ($this->security->getUser() !== null) {
            return;
        }

        if (preg_match('#^/kiosk/([0-9a-f-]+)/(?:punch|pin-setup|logout|session/idle-status|session/keepalive)$#i', $path, $matches) !== 1) {
            return;
        }

        try {
            $parsedFacilityId = FacilityId::fromString($matches[1]);
        } catch (\InvalidArgumentException) {
            return;
        }

        $isIdleEndpoint = str_ends_with($path, '/session/idle-status') || str_ends_with($path, '/session/keepalive');

        if ($this->isJsonRequest($request) || $isIdleEndpoint) {
            $kioskTimeoutUrl = $this->urlGenerator->generate('app_kiosk_login', [
                'facilityId' => $parsedFacilityId->toString(),
                'reason' => 'timeout',
            ]);
            $event->setResponse($this->buildExpiredJsonResponse($kioskTimeoutUrl));

            return;
        }

        $kioskLoginUrl = $this->urlGenerator->generate('app_kiosk_login', [
            'facilityId' => $parsedFacilityId->toString(),
        ]);

        $response = new RedirectResponse($kioskLoginUrl, Response::HTTP_SEE_OTHER);
        $response->headers->set('Cache-Control', 'no-store, private');
        $event->setResponse($response);
    }

    private function handleKioskLogoutException(
        ExceptionEvent $event,
        Request $request,
        string $path,
        \Throwable $throwable,
    ): bool {
        if (!$request->isMethod('POST')) {
            return false;
        }

        if (
            !$throwable instanceof InvalidCsrfTokenException
            && !$throwable instanceof LogoutException
            && !$throwable instanceof AccessDeniedException
            && !$throwable instanceof AccessDeniedHttpException
            && !$throwable instanceof BadRequestHttpException
        ) {
            return false;
        }

        $facilityId = $this->resolveKioskLogoutFacilityId($request, $path);
        if ($facilityId === null) {
            return false;
        }

        $this->tokenStorage->setToken(null);
        if ($request->hasSession()) {
            try {
                $session = $request->getSession();
                if ($session->isStarted() || $request->hasPreviousSession()) {
                    if (!$session->isStarted()) {
                        $session->start();
                    }
                    $session->invalidate();
                }
            } catch (\RuntimeException) {
                // Ignore session cleanup errors during forced kiosk logout recovery
            }
        }

        $kioskLoginUrl = $this->urlGenerator->generate('app_kiosk_login', [
            'facilityId' => $facilityId->toString(),
        ]);
        $response = new RedirectResponse($kioskLoginUrl, Response::HTTP_SEE_OTHER);
        $response->headers->set('Cache-Control', 'no-store, private');
        $event->setResponse($response);

        return true;
    }

    private function resolveKioskLogoutFacilityId(Request $request, string $path): ?FacilityId
    {
        if (preg_match('#^/kiosk/([0-9a-f-]+)/logout$#i', $path, $matches) === 1) {
            try {
                return FacilityId::fromString($matches[1]);
            } catch (\InvalidArgumentException) {
                return null;
            }
        }

        if ($path !== '/logout' || !$request->hasSession()) {
            return null;
        }

        try {
            $session = $request->getSession();
            if (!$request->hasPreviousSession() && !$session->isStarted()) {
                return null;
            }

            $rawFacilityId = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
            if (!is_string($rawFacilityId) || trim($rawFacilityId) === '') {
                $rawFacilityId = $session->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID);
            }

            if (!is_string($rawFacilityId) || trim($rawFacilityId) === '') {
                return null;
            }

            return FacilityId::fromString(trim($rawFacilityId));
        } catch (\InvalidArgumentException|\RuntimeException) {
            return null;
        }
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if ($request->attributes->getBoolean('_stateless')) {
            return;
        }

        $path = $request->getPathInfo();
        if ($this->isAssetOrProfilerPath($path)) {
            return;
        }

        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if (!$request->hasPreviousSession() && !$session->isStarted()) {
            return;
        }

        $kioskFacilityId = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        if (!is_string($kioskFacilityId) || $kioskFacilityId === '') {
            return;
        }

        if ($this->security->getUser() === null) {
            $session->remove(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
            $session->remove(KioskSessionKeys::LAST_ACTIVITY_AT);
            $session->remove(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT);

            return;
        }

        $logoutPath = sprintf('/kiosk/%s/logout', $kioskFacilityId);
        $isLogoutRequest = ($path === $logoutPath || $path === '/logout') && $request->isMethod('POST');
        $isKioskIdleEndpoint = $this->isKioskIdleEndpoint($request, $kioskFacilityId);

        $effectiveTimeout = $this->resolveEffectiveKioskTimeout($kioskFacilityId);
        $nowTimestamp = $this->idleTimeoutClock->nowTimestamp();
        $expiresAt = $session->get(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT);
        if (!is_int($expiresAt)) {
            $legacyLastActivity = $session->get(KioskSessionKeys::LAST_ACTIVITY_AT);
            if (is_int($legacyLastActivity)) {
                $expiresAt = $legacyLastActivity + $effectiveTimeout;
            }
        }

        if (
            !$isLogoutRequest
            && is_int($expiresAt)
            && $nowTimestamp >= $expiresAt
        ) {
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            $kioskLoginUrl = $this->urlGenerator->generate('app_kiosk_login', [
                'facilityId' => $kioskFacilityId,
                'reason' => 'timeout',
            ]);
            if ($this->isJsonRequest($request) || $isKioskIdleEndpoint) {
                $event->setResponse($this->buildExpiredJsonResponse($kioskLoginUrl));

                return;
            }

            $event->setResponse(new RedirectResponse($kioskLoginUrl));

            return;
        }

        if ($path === '/') {
            $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $nowTimestamp);
            $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, $nowTimestamp + $effectiveTimeout);
            $event->setResponse(new RedirectResponse(
                $this->urlGenerator->generate('app_kiosk_punch', ['facilityId' => $kioskFacilityId]),
            ));

            return;
        }

        if ($this->isAllowedKioskRequest($request, $kioskFacilityId)) {
            if (!$isLogoutRequest && !$isKioskIdleEndpoint) {
                $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $nowTimestamp);
                $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, $nowTimestamp + $effectiveTimeout);
            }

            return;
        }

        if ($this->isJsonRequest($request) || $path === '/session/idle-status' || $path === '/session/keepalive') {
            $response = new JsonResponse([
                'error' => self::FORBIDDEN_MESSAGE,
            ], Response::HTTP_FORBIDDEN);
            $response->headers->set('Cache-Control', 'no-store, private');
            $event->setResponse($response);

            return;
        }

        $punchUrl = $this->urlGenerator->generate('app_kiosk_punch', ['facilityId' => $kioskFacilityId]);
        $escapedPunchUrl = htmlspecialchars($punchUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedMessage = htmlspecialchars(self::FORBIDDEN_MESSAGE, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = sprintf(
            '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><title>Zugriff eingeschraenkt</title></head><body><main><h1>Zugriff im Kiosk-PIN-Modus eingeschraenkt</h1><p>%s</p><p><a href="%s">Zurueck zur Kiosk-Stempeluhr</a></p></main></body></html>',
            $escapedMessage,
            $escapedPunchUrl,
        );

        $event->setResponse(new Response($html, Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/html; charset=UTF-8']));
    }

    private function buildExpiredJsonResponse(string $redirectUrl): JsonResponse
    {
        $response = new JsonResponse([
            'authenticated' => false,
            'expired' => true,
            'redirectUrl' => $redirectUrl,
            'error' => self::IDLE_EXPIRED_MESSAGE,
            'redirect' => $redirectUrl,
        ], Response::HTTP_UNAUTHORIZED);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function resolveEffectiveKioskTimeout(string $facilityId): int
    {
        $settings = $this->settingsProvider->getSettings();
        $override = null;

        try {
            $summary = $this->facilityDirectory->findSummaryById(FacilityId::fromString($facilityId));
            $override = $summary?->kioskIdleTimeoutSecondsOverride;
        } catch (\InvalidArgumentException) {
            $override = null;
        }

        return IdleTimeoutPolicy::resolveEffectiveKioskTimeout($override, $settings);
    }

    private function isKioskIdleEndpoint(Request $request, string $facilityId): bool
    {
        $path = $request->getPathInfo();
        $method = $request->getMethod();

        if ($path === sprintf('/kiosk/%s/session/idle-status', $facilityId) && $method === 'GET') {
            return true;
        }

        return $path === sprintf('/kiosk/%s/session/keepalive', $facilityId) && $method === 'POST';
    }

    private function isAllowedKioskRequest(Request $request, string $facilityId): bool
    {
        $path = $request->getPathInfo();
        $method = $request->getMethod();

        if ($path === sprintf('/kiosk/%s/punch', $facilityId) && ($method === 'GET' || $method === 'POST')) {
            return true;
        }

        if ($this->isKioskIdleEndpoint($request, $facilityId)) {
            return true;
        }

        if ($path === sprintf('/kiosk/%s/logout', $facilityId) && $method === 'POST') {
            return true;
        }

        if ($path === '/logout' && $method === 'POST') {
            return true;
        }

        if (($path === '/impressum' || $path === '/datenschutz') && $method === 'GET') {
            return true;
        }

        $avatarPattern = sprintf('#^/kiosk/%s/avatar/[0-9a-f-]+$#i', preg_quote($facilityId, '#'));
        if ($method === 'GET' && preg_match($avatarPattern, $path) === 1) {
            return true;
        }

        return $method === 'GET'
        && (
            $path === sprintf('/kiosk/%s/manifest.webmanifest', $facilityId)
            || $path === sprintf('/kiosk/%s/sw.js', $facilityId)
        );
    }

    private function isAssetOrProfilerPath(string $path): bool
    {
        return $path === '/favicon.ico'
            || str_starts_with($path, '/_profiler')
            || str_starts_with($path, '/_wdt')
            || str_starts_with($path, '/assets/')
            || str_starts_with($path, '/build/')
            || str_starts_with($path, '/brand-icons/')
            || preg_match('#^/kiosk/[0-9a-f-]+/(?:manifest\.webmanifest|sw\.js|avatar/[0-9a-f-]+)$#i', $path) === 1;
    }

    private function isJsonRequest(Request $request): bool
    {
        if ($request->isXmlHttpRequest()) {
            return true;
        }

        if ($request->getContentTypeFormat() === 'json') {
            return true;
        }

        $accept = strtolower((string) $request->headers->get('Accept', ''));

        return str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
    }
}
