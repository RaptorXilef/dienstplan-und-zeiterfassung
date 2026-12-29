<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Http;

use App\SharedKernel\Domain\SecurityHeadersPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        private SecurityHeadersPolicy $policy = new SecurityHeadersPolicy(),
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -10],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();

        $headers = $this->policy->buildHeaders(
            environment: $this->environment,
            pathInfo: $request->getPathInfo(),
            isSecure: $request->isSecure(),
        );

        foreach ($headers as $name => $value) {
            if ($name === 'Referrer-Policy' && strtolower((string) $response->headers->get('Referrer-Policy', '')) === 'no-referrer') {
                continue;
            }

            $response->headers->set($name, $value);
        }

        $pathInfo = $request->getPathInfo();
        $isKioskSensitivePath = ($pathInfo === '/kiosk' || str_starts_with($pathInfo, '/kiosk/'))
            && !str_ends_with($pathInfo, '/manifest.webmanifest');
        $isAuthenticated = !$request->attributes->getBoolean('_stateless')
            && $this->security->getUser() !== null;
        $contentDisposition = strtolower((string) $response->headers->get('Content-Disposition', ''));
        $isAttachmentDownload = str_contains($contentDisposition, 'attachment');
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        $isPrivateCachedImage = !$isKioskSensitivePath
            && str_starts_with($contentType, 'image/')
            && str_contains(strtolower((string) $response->headers->get('Cache-Control', '')), 'private');

        if ($isKioskSensitivePath || $this->policy->shouldApplyPrivateNoStoreCache($isAuthenticated, $isAttachmentDownload, $isPrivateCachedImage)) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }
    }
}
