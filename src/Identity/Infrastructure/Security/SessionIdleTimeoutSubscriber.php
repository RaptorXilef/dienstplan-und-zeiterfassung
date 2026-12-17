<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final readonly class SessionIdleTimeoutSubscriber implements EventSubscriberInterface
{
    public const string SESSION_KEY = '_identity.last_activity_at';
    public const string EXPIRED_MESSAGE = 'Ihre Sitzung ist aus Sicherheitsgruenden nach laengerer Inaktivitaet abgelaufen. Bitte melden Sie sich erneut an.';

    public function __construct(
        private Security $security,
        private TokenStorageInterface $tokenStorage,
        private ClockInterface $clock,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire('%env(int:APP_SESSION_IDLE_TIMEOUT)%')]
        private int $idleTimeoutSeconds = 7200,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 6],
            LoginSuccessEvent::class => ['onLoginSuccess', 15],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $request->getSession()->set(self::SESSION_KEY, $this->clock->now()->getTimestamp());
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $this->idleTimeoutSeconds <= 0) {
            return;
        }

        $request = $event->getRequest();
        if ($request->attributes->getBoolean('_stateless') || $this->isBypassedPath($request->getPathInfo())) {
            return;
        }

        if ($this->security->getUser() === null) {
            return;
        }

        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session->has(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID)) {
            return;
        }

        $nowTimestamp = $this->clock->now()->getTimestamp();
        $lastActivity = $session->get(self::SESSION_KEY);

        if (is_int($lastActivity) && ($nowTimestamp - $lastActivity) > $this->idleTimeoutSeconds) {
            $loginUrl = $this->resolveRedirectUrl($session->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID));
            $this->tokenStorage->setToken(null);
            $session->invalidate();

            if ($this->isJsonRequest($request)) {
                $event->setResponse(new JsonResponse([
                    'error' => self::EXPIRED_MESSAGE,
                    'redirect' => $loginUrl,
                ], Response::HTTP_UNAUTHORIZED));

                return;
            }

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('warning', self::EXPIRED_MESSAGE);
            }

            $event->setResponse(new RedirectResponse($loginUrl));

            return;
        }

        $session->set(self::SESSION_KEY, $nowTimestamp);
    }

    private function resolveRedirectUrl(mixed $originFacilityId): string
    {
        if (is_string($originFacilityId) && trim($originFacilityId) !== '') {
            try {
                $parsedFacilityId = FacilityId::fromString(trim($originFacilityId));

                return $this->urlGenerator->generate('app_kiosk_login', [
                    'facilityId' => $parsedFacilityId->toString(),
                ]);
            } catch (\InvalidArgumentException) {
                // Fall back to standard /login for invalid values
            }
        }

        return $this->urlGenerator->generate('app_login');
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
