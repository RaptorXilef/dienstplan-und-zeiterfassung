<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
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
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final readonly class MfaEnforcementSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        private UserPasskeyRepositoryInterface $passkeyRepository,
        private MfaSessionState $mfaSessionState,
        private UrlGeneratorInterface $urlGenerator,
        private MfaEnforcementPolicy $mfaEnforcementPolicy = new MfaEnforcementPolicy(),
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 5],
            LoginSuccessEvent::class => ['onLoginSuccess', 10],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof UserEntity) {
            return;
        }

        $hasMfa = $this->hasConfiguredMfa($user);
        $setupRequired = !$hasMfa && $this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole());

        $this->mfaSessionState->resetForNewLogin($setupRequired);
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
        if (!$user instanceof UserEntity) {
            return;
        }

        $hasMfa = $this->hasConfiguredMfa($user);
        $isMandatory = $this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole());

        // Case B: Mandatory MFA role without any configured MFA method (including after admin MFA reset)
        if ($isMandatory && !$hasMfa) {
            $this->mfaSessionState->clearVerified();
            $this->mfaSessionState->setSetupRequired(true);

            if ($this->isAllowedDuringMandatorySetup($path)) {
                return;
            }

            $securityUrl = $this->urlGenerator->generate('identity_security_index');
            if ($this->isJsonRequest($request)) {
                $event->setResponse(new JsonResponse([
                    'error' => 'Fuer Ihre Rolle ist die Einrichtung einer Zwei-Faktor-Authentifizierung verpflichtend.',
                    'redirect' => $securityUrl,
                ], Response::HTTP_FORBIDDEN));

                return;
            }

            $event->setResponse(new RedirectResponse($securityUrl));

            return;
        }

        // Already MFA-verified for this user in the current session
        if ($this->mfaSessionState->isVerifiedFor($user->getId())) {
            return;
        }

        // Case A: User has MFA configured (mandatory or optional) and has not completed MFA in this session
        if ($hasMfa) {
            if ($this->isAllowedDuringMfaChallenge($path)) {
                return;
            }

            $verifyUrl = $this->urlGenerator->generate('identity_mfa_verify');
            if ($this->isJsonRequest($request)) {
                $event->setResponse(new JsonResponse([
                    'error' => 'Bitte bestaetigen Sie zuerst Ihren zweiten Faktor (MFA).',
                    'redirect' => $verifyUrl,
                ], Response::HTTP_FORBIDDEN));

                return;
            }

            if ($request->isMethod('GET')) {
                $this->mfaSessionState->rememberTargetPath($request->getRequestUri());
            }

            $event->setResponse(new RedirectResponse($verifyUrl));
        }
    }

    private function hasConfiguredMfa(UserEntity $user): bool
    {
        if ($user->isTotpEnabled()) {
            return true;
        }

        return $this->passkeyRepository->countByUserId($user->getId()) > 0;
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

    private function isAllowedDuringMfaChallenge(string $path): bool
    {
        return in_array($path, [
            '/mfa/verify',
            '/mfa/passkey/options',
            '/mfa/passkey/verify',
            '/session/idle-status',
            '/session/keepalive',
            '/logout',
        ], true);
    }

    private function isAllowedDuringMandatorySetup(string $path): bool
    {
        return $path === '/account/security'
            || $path === '/account/security/password'
            || str_starts_with($path, '/account/security/totp/')
            || str_starts_with($path, '/account/security/passkeys/')
            || $path === '/session/idle-status'
            || $path === '/session/keepalive'
            || $path === '/logout';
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
