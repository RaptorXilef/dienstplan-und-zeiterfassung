<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\IdleTimeoutClockInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final readonly class SessionIdleTimeoutSubscriber implements EventSubscriberInterface
{
    public const string SESSION_KEY = IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT;
    public const string EXPIRED_MESSAGE = 'Ihre Sitzung ist aus Sicherheitsgruenden nach laengerer Inaktivitaet abgelaufen. Bitte melden Sie sich erneut an.';

    public function __construct(
        private Security $security,
        private TokenStorageInterface $tokenStorage,
        private IdleTimeoutClockInterface $idleTimeoutClock,
        private SystemIdleTimeoutSettingsProviderInterface $settingsProvider,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 6],
            KernelEvents::EXCEPTION => ['onKernelException', 5],
            LoginSuccessEvent::class => ['onLoginSuccess', 15],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $user = $event->getUser();
        $settings = $this->settingsProvider->getSettings();
        $userTimeout = $user instanceof UserEntity ? $user->getIdleTimeoutSeconds() : null;
        $effectiveTimeout = IdleTimeoutPolicy::resolveEffectiveNormalTimeout($userTimeout, $settings);

        $request->getSession()->set(
            IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT,
            $this->idleTimeoutClock->nowTimestamp() + $effectiveTimeout,
        );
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

        $path = $event->getRequest()->getPathInfo();
        if ($path !== '/session/idle-status' && $path !== '/session/keepalive') {
            return;
        }

        $redirectUrl = $this->urlGenerator->generate('app_login', ['reason' => 'timeout']);
        $event->setResponse($this->buildExpiredJsonResponse($redirectUrl));
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();
        if ($request->attributes->getBoolean('_stateless') || $this->isBypassedPath($path)) {
            return;
        }

        $user = $this->security->getUser();
        if ($user === null) {
            return;
        }

        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session->has(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID)) {
            return;
        }

        $settings = $this->settingsProvider->getSettings();
        $userTimeout = $user instanceof UserEntity ? $user->getIdleTimeoutSeconds() : null;
        $effectiveTimeout = IdleTimeoutPolicy::resolveEffectiveNormalTimeout($userTimeout, $settings);

        $nowTimestamp = $this->idleTimeoutClock->nowTimestamp();
        $expiresAt = $session->get(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT);

        if (is_int($expiresAt) && $nowTimestamp >= $expiresAt) {
            $redirectUrl = $this->resolveRedirectUrl($session->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID));
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            if ($this->isJsonRequest($request) || $this->isIdleEndpoint($path)) {
                $event->setResponse($this->buildExpiredJsonResponse($redirectUrl));

                return;
            }

            $event->setResponse(new RedirectResponse($redirectUrl));

            return;
        }

        // Non-extending status endpoint and CSRF-protected keepalive manage expiry explicitly in the controller
        if ($this->isIdleEndpoint($path)) {
            return;
        }

        $session->set(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT, $nowTimestamp + $effectiveTimeout);
    }

    private function buildExpiredJsonResponse(string $redirectUrl): JsonResponse
    {
        $response = new JsonResponse([
            'authenticated' => false,
            'expired' => true,
            'redirectUrl' => $redirectUrl,
            'error' => self::EXPIRED_MESSAGE,
            'redirect' => $redirectUrl,
        ], Response::HTTP_UNAUTHORIZED);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function resolveRedirectUrl(mixed $originFacilityId): string
    {
        if (is_string($originFacilityId) && trim($originFacilityId) !== '') {
            try {
                $parsedFacilityId = FacilityId::fromString(trim($originFacilityId));

                return $this->urlGenerator->generate('app_kiosk_login', [
                    'facilityId' => $parsedFacilityId->toString(),
                    'reason' => 'timeout',
                ]);
            } catch (\InvalidArgumentException) {
                // Fall back to standard /login?reason=timeout for invalid values
            }
        }

        return $this->urlGenerator->generate('app_login', ['reason' => 'timeout']);
    }

    private function isIdleEndpoint(string $path): bool
    {
        return $path === '/session/idle-status' || $path === '/session/keepalive';
    }

    private function isBypassedPath(string $path): bool
    {
        return $path === '/login'
            || str_starts_with($path, '/login/')
            || $path === '/impressum'
            || $path === '/datenschutz'
            || $path === '/forgot-password'
            || str_starts_with($path, '/reset-password/')
            || $path === '/logout'
            || $path === '/setup'
            || str_starts_with($path, '/setup/')
            || $path === '/deploy'
            || str_starts_with($path, '/deploy/')
            || $path === '/cron'
            || str_starts_with($path, '/cron/')
            || $path === '/kiosk'
            || preg_match('#^/kiosk/[0-9a-f-]+(?:/(?:pin-login|password-login|forget-card|manifest\.webmanifest|sw\.js|avatar/[0-9a-f-]+))?$#i', $path) === 1
            || $path === '/favicon.ico'
            || str_starts_with($path, '/_profiler')
            || str_starts_with($path, '/_wdt')
            || str_starts_with($path, '/assets/')
            || str_starts_with($path, '/build/')
            || str_starts_with($path, '/brand-icons/');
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
