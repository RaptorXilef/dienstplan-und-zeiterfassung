<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class PasswordChangeEnforcementSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 4],
        ];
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

        if ($this->isAlwaysBypassedPath($path)) {
            return;
        }

        if ($this->isKioskPunchOnlyAllowedPath($request, $path)) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof UserEntity || !$user->mustChangePassword()) {
            return;
        }

        if ($this->isAllowedDuringPasswordChange($path)) {
            return;
        }

        $securityUrl = $this->urlGenerator->generate('identity_security_index').'#zugangsdaten';
        if ($this->isJsonRequest($request)) {
            $event->setResponse(new JsonResponse([
                'error' => 'Bitte aendern Sie zuerst Ihr Initialpasswort unter Konto & Sicherheit.',
                'redirect' => $securityUrl,
            ], Response::HTTP_FORBIDDEN));

            return;
        }

        $event->setResponse(new RedirectResponse($securityUrl));
    }

    private function isAlwaysBypassedPath(string $path): bool
    {
        return $path === '/deploy'
            || str_starts_with($path, '/deploy/')
            || $path === '/cron'
            || str_starts_with($path, '/cron/')
            || $path === '/setup'
            || str_starts_with($path, '/setup/')
            || $path === '/impressum'
            || $path === '/datenschutz'
            || $path === '/login'
            || $path === '/login/csrf-refresh'
            || $path === '/login/passkey/options'
            || $path === '/login/passkey/verify'
            || $path === '/forgot-password'
            || str_starts_with($path, '/reset-password/')
            || str_starts_with($path, '/account/email-confirm/')
            || $path === '/logout'
            || $this->isPublicKioskPath($path)
            || $path === '/favicon.ico'
            || str_starts_with($path, '/_profiler')
            || str_starts_with($path, '/_wdt')
            || str_starts_with($path, '/assets/')
            || str_starts_with($path, '/build/')
            || str_starts_with($path, '/brand-icons/');
    }

    private function isPublicKioskPath(string $path): bool
    {
        return $path === '/kiosk'
            || preg_match('#^/kiosk/[0-9a-f-]+(?:/(?:pin-login|password-login|forget-card|logout|manifest\.webmanifest|sw\.js|avatar/[0-9a-f-]+))?$#i', $path) === 1;
    }

    private function isKioskPunchOnlyAllowedPath(Request $request, string $path): bool
    {
        if (!$request->hasSession()) {
            return false;
        }

        $session = $request->getSession();
        if (!$request->hasPreviousSession() && !$session->isStarted()) {
            return false;
        }

        $kioskFacilityId = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        if (!is_string($kioskFacilityId) || $kioskFacilityId === '') {
            return false;
        }

        return $path === sprintf('/kiosk/%s/punch', $kioskFacilityId)
            || $path === sprintf('/kiosk/%s/logout', $kioskFacilityId)
            || $path === sprintf('/kiosk/%s/session/idle-status', $kioskFacilityId)
            || $path === sprintf('/kiosk/%s/session/keepalive', $kioskFacilityId)
            || preg_match(sprintf('#^/kiosk/%s/avatar/[0-9a-f-]+$#i', preg_quote($kioskFacilityId, '#')), $path) === 1;
    }

    private function isAllowedDuringPasswordChange(string $path): bool
    {
        return in_array($path, [
            '/account/security',
            '/account/security/password',
            '/session/idle-status',
            '/session/keepalive',
            '/logout',
        ], true);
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
