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
        #[Autowire('%kernel.environment%')]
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
            $response->headers->set($name, $value);
        }

        $isAuthenticated = $this->security->getUser() !== null;
        $contentDisposition = strtolower((string) $response->headers->get('Content-Disposition', ''));
        $isAttachmentDownload = str_contains($contentDisposition, 'attachment');

        if ($this->policy->shouldApplyPrivateNoStoreCache($isAuthenticated, $isAttachmentDownload)) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }
    }
}
