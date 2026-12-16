<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Identity\KioskSessionKeys;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Redirects any kiosk-originated session (PIN or email+password login via /kiosk/{facilityId})
 * back to the originating facility's /kiosk/{facilityId} screen upon logout instead of /login.
 */
#[AsEventListener(event: LogoutEvent::class, priority: 128)]
final readonly class KioskLogoutRedirectSubscriber
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        $originFacilityId = $session->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID);
        if (!is_string($originFacilityId) || trim($originFacilityId) === '') {
            $originFacilityId = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        }

        if (!is_string($originFacilityId) || trim($originFacilityId) === '') {
            return;
        }

        try {
            $parsedFacilityId = FacilityId::fromString(trim($originFacilityId));
        } catch (\InvalidArgumentException) {
            return;
        }

        $kioskUrl = $this->urlGenerator->generate('app_kiosk_login', [
            'facilityId' => $parsedFacilityId->toString(),
        ]);
        $event->setResponse(new RedirectResponse($kioskUrl));
    }
}
