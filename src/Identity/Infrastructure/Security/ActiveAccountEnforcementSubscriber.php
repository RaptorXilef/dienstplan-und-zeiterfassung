<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\SecurityBundle\Security;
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

/**
 * Pure read-only active-session guard.
 * Immediately revokes an authenticated session when the user account has been deactivated,
 * anonymized, or has passed its configured accessEndDate - WITHOUT performing any DB writes.
 */
final readonly class ActiveAccountEnforcementSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        private TokenStorageInterface $tokenStorage,
        private ClockInterface $clock,
        private UrlGeneratorInterface $urlGenerator,
        private AccountLifecyclePolicy $lifecyclePolicy = new AccountLifecyclePolicy(),
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 7],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if ($request->attributes->getBoolean('_stateless') || $this->isBypassedPath($request->getPathInfo())) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof UserEntity) {
            return;
        }

        $now = $this->clock->now();
        if ($user->isEffectivelyActive($now)) {
            return;
        }

        $message = $this->lifecyclePolicy->inactiveBlockMessage(
            accessEndDate: $user->getAccessEndDate(),
            anonymizedAt: $user->getAnonymizedAt(),
            now: $now,
        );

        $originKioskFacilityId = null;
        if ($request->hasSession()) {
            $originKioskFacilityId = $request->getSession()->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID);
        }

        $redirectUrl = $this->resolveRedirectUrl($originKioskFacilityId);
        $this->tokenStorage->setToken(null);

        if ($request->hasSession()) {
            $session = $request->getSession();
            $session->invalidate();

            if (!$this->isJsonRequest($request) && $session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('error', $message);
            }
        }

        if ($this->isJsonRequest($request)) {
            $event->setResponse(new JsonResponse([
                'error' => $message,
                'redirect' => $redirectUrl,
            ], Response::HTTP_UNAUTHORIZED));

            return;
        }

        $event->setResponse(new RedirectResponse($redirectUrl));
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
                // Fall back to standard /login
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
            || preg_match('#^/kiosk/[0-9a-f-]+(?:/(?:pin-login|password-login|forget-card|logout|manifest\.webmanifest|sw\.js|avatar/[0-9a-f-]+))?$#i', $path) === 1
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
