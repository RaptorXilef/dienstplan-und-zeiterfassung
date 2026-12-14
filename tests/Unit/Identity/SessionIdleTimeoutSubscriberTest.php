<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Infrastructure\Security\SessionIdleTimeoutSubscriber;
use App\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class SessionIdleTimeoutSubscriberTest extends TestCase
{
    public function testZeroTimeoutDisablesIdleExpiration(): void
    {
        $clock = new MutableClock();
        $clock->setNow(new \DateTimeImmutable('2026-06-15 20:00:00', new \DateTimeZone('UTC')));

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new InMemoryUser('user@example.test', 'pw'));

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::never())->method('setToken');

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $subscriber = new SessionIdleTimeoutSubscriber(
            security: $security,
            tokenStorage: $tokenStorage,
            clock: $clock,
            urlGenerator: $urlGenerator,
            idleTimeoutSeconds: 0,
        );

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set(SessionIdleTimeoutSubscriber::SESSION_KEY, (new \DateTimeImmutable('2026-06-15 08:00:00', new \DateTimeZone('UTC')))->getTimestamp());

        $request = Request::create('/facilities');
        $request->setSession($session);

        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $subscriber->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    public function testBypassedPathsAreNotInterruptedEvenWhenSessionIsStale(): void
    {
        $clock = new MutableClock();
        $clock->setNow(new \DateTimeImmutable('2026-06-15 20:00:00', new \DateTimeZone('UTC')));

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new InMemoryUser('user@example.test', 'pw'));

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::never())->method('setToken');

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $subscriber = new SessionIdleTimeoutSubscriber(
            security: $security,
            tokenStorage: $tokenStorage,
            clock: $clock,
            urlGenerator: $urlGenerator,
            idleTimeoutSeconds: 60,
        );

        foreach (['/login', '/logout', '/setup', '/deploy/migrate', '/_profiler/abc', '/_wdt/xyz'] as $path) {
            $session = new Session(new MockArraySessionStorage());
            $session->start();
            $session->set(SessionIdleTimeoutSubscriber::SESSION_KEY, 1);

            $request = Request::create($path);
            $request->setSession($session);

            $event = new RequestEvent(
                $this->createStub(HttpKernelInterface::class),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
            );

            $subscriber->onKernelRequest($event);

            self::assertNull($event->getResponse(), sprintf('Path %s should bypass idle timeout.', $path));
        }
    }
}
