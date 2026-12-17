<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class KioskSessionRestrictionSubscriber implements EventSubscriberInterface
{
    public const string IDLE_EXPIRED_MESSAGE = 'Die Kiosk-Stempeluhr-Sitzung wurde nach kurzer Inaktivitaet automatisch abgemeldet.';
    public const string FORBIDDEN_MESSAGE = 'Im Kiosk-PIN-Modus ist ausschliesslich die Stempeluhr (Ein-/Auschecken und Pause) freigegeben.';

    public function __construct(
        private Security $security,
        private TokenStorageInterface $tokenStorage,
        private ClockInterface $clock,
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

        if (!$event->getThrowable() instanceof AccessDeniedException) {
            return;
        }

        if ($this->security->getUser() !== null) {
            return;
        }

        $request = $event->getRequest();
        if (preg_match('#^/kiosk/([0-9a-f-]+)/(?:punch|pin-setup|logout)$#i', $request->getPathInfo(), $matches) !== 1) {
            return;
        }

        try {
            $parsedFacilityId = FacilityId::fromString($matches[1]);
        } catch (\InvalidArgumentException) {
            return;
        }

        $kioskLoginUrl = $this->urlGenerator->generate('app_kiosk_login', [
            'facilityId' => $parsedFacilityId->toString(),
        ]);

        if ($this->isJsonRequest($request)) {
            $event->setResponse(new JsonResponse([
                'error' => self::IDLE_EXPIRED_MESSAGE,
                'redirect' => $kioskLoginUrl,
            ], Response::HTTP_UNAUTHORIZED));

            return;
        }

        if ($request->hasSession()) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('warning', self::IDLE_EXPIRED_MESSAGE);
            }
        }

        $event->setResponse(new RedirectResponse($kioskLoginUrl, Response::HTTP_SEE_OTHER));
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

            return;
        }

        $logoutPath = sprintf('/kiosk/%s/logout', $kioskFacilityId);
        $isLogoutRequest = ($path === $logoutPath || $path === '/logout') && $request->isMethod('POST');

        $nowTimestamp = $this->clock->now()->getTimestamp();
        $lastActivity = $session->get(KioskSessionKeys::LAST_ACTIVITY_AT);

        if (
            !$isLogoutRequest
            && is_int($lastActivity)
            && ($nowTimestamp - $lastActivity) > KioskSessionKeys::KIOSK_IDLE_TIMEOUT_SECONDS
        ) {
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            $kioskLoginUrl = $this->urlGenerator->generate('app_kiosk_login', ['facilityId' => $kioskFacilityId]);
            if ($this->isJsonRequest($request)) {
                $event->setResponse(new JsonResponse([
                    'error' => self::IDLE_EXPIRED_MESSAGE,
                    'redirect' => $kioskLoginUrl,
                ], Response::HTTP_UNAUTHORIZED));

                return;
            }

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('warning', self::IDLE_EXPIRED_MESSAGE);
            }

            $event->setResponse(new RedirectResponse($kioskLoginUrl));

            return;
        }

        if ($path === '/') {
            $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $nowTimestamp);
            $event->setResponse(new RedirectResponse(
                $this->urlGenerator->generate('app_kiosk_punch', ['facilityId' => $kioskFacilityId]),
            ));

            return;
        }

        if ($this->isAllowedKioskRequest($request, $kioskFacilityId)) {
            if (!$isLogoutRequest) {
                $session->set(KioskSessionKeys::LAST_ACTIVITY_AT, $nowTimestamp);
            }

            return;
        }

        if ($this->isJsonRequest($request)) {
            $event->setResponse(new JsonResponse([
                'error' => self::FORBIDDEN_MESSAGE,
            ], Response::HTTP_FORBIDDEN));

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

    private function isAllowedKioskRequest(Request $request, string $facilityId): bool
    {
        $path = $request->getPathInfo();
        $method = $request->getMethod();

        if ($path === sprintf('/kiosk/%s/punch', $facilityId) && ($method === 'GET' || $method === 'POST')) {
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
