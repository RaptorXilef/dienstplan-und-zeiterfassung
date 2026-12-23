<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\IdleTimeoutSettingsDto;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Identity\Infrastructure\Security\SessionIdleTimeoutSubscriber;
use App\Tests\Support\MutableIdleTimeoutClock;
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
    public function testIdleStatusRequestDoesNotExtendSessionExpiry(): void
    {
        $clock = new MutableIdleTimeoutClock();
        $clock->freeze(1_766_500_000);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new InMemoryUser('user@example.test', 'pw'));

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::never())->method('setToken');

        $settingsProvider = $this->createStub(SystemIdleTimeoutSettingsProviderInterface::class);
        $settingsProvider->method('getSettings')->willReturn(IdleTimeoutPolicy::defaultSettings());

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $subscriber = new SessionIdleTimeoutSubscriber(
            security: $security,
            tokenStorage: $tokenStorage,
            idleTimeoutClock: $clock,
            settingsProvider: $settingsProvider,
            urlGenerator: $urlGenerator,
        );

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $initialExpiresAt = 1_766_500_300;
        $session->set(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT, $initialExpiresAt);

        $request = Request::create('/session/idle-status', 'GET');
        $request->setSession($session);

        $event = new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $subscriber->onKernelRequest($event);

        self::assertNull($event->getResponse());
        self::assertSame($initialExpiresAt, $session->get(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT));
    }

    public function testBypassedPathsAreNotInterruptedEvenWhenSessionIsStale(): void
    {
        $clock = new MutableIdleTimeoutClock();
        $clock->freeze(1_766_500_000);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(new InMemoryUser('user@example.test', 'pw'));

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects(self::never())->method('setToken');

        $settingsProvider = $this->createStub(SystemIdleTimeoutSettingsProviderInterface::class);
        $settingsProvider->method('getSettings')->willReturn(new IdleTimeoutSettingsDto(30, 1800, 60, 60, 15));

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);

        $subscriber = new SessionIdleTimeoutSubscriber(
            security: $security,
            tokenStorage: $tokenStorage,
            idleTimeoutClock: $clock,
            settingsProvider: $settingsProvider,
            urlGenerator: $urlGenerator,
        );

        foreach (['/login', '/logout', '/setup', '/deploy/migrate', '/_profiler/abc', '/_wdt/xyz'] as $path) {
            $session = new Session(new MockArraySessionStorage());
            $session->start();
            $session->set(IdleTimeoutSessionKeys::NORMAL_EXPIRES_AT, 1);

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
