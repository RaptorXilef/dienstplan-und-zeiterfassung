<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Security\AuthRateLimiterInterface;
use App\Identity\Domain\SecurityAuditAction;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final readonly class LoginRateLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private AuthRateLimiterInterface $rateLimiter,
        private SecurityAuditLogger $auditLogger,
        private RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Run after CSRF validation (512) and before UserChecker (256) and credential check (0).
            CheckPassportEvent::class => ['onCheckPassport', 300],
            LoginFailureEvent::class => ['onLoginFailure', 0],
            LoginSuccessEvent::class => ['onLoginSuccess', 20],
        ];
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(PasswordCredentials::class) || !$passport->hasBadge(UserBadge::class)) {
            return;
        }

        $userBadge = $passport->getBadge(UserBadge::class);
        if (!$userBadge instanceof UserBadge) {
            return;
        }

        $email = $userBadge->getUserIdentifier();
        $clientIp = $this->resolveClientIp();
        $status = $this->rateLimiter->checkLogin($email, $clientIp);

        if (!$status->allowed) {
            $this->auditLogger->record(
                actor: null,
                action: SecurityAuditAction::LoginRateLimited,
                targetType: 'auth',
                targetId: null,
                metadata: [
                    'endpoint' => 'login',
                    'email_hash' => hash('sha256', strtolower(trim($email))),
                    'retry_after_seconds' => $status->retryAfterSeconds,
                ],
            );

            throw new LoginThrottledException(self::formatLockoutMessage($status->retryAfterSeconds), $status->retryAfterSeconds);
        }
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $exception = $event->getException();
        if ($exception instanceof LoginThrottledException || $exception instanceof InvalidCsrfTokenException) {
            return;
        }

        $passport = $event->getPassport();
        if ($passport === null || !$passport->hasBadge(PasswordCredentials::class) || !$passport->hasBadge(UserBadge::class)) {
            return;
        }

        $userBadge = $passport->getBadge(UserBadge::class);
        if (!$userBadge instanceof UserBadge) {
            return;
        }

        $clientIp = $event->getRequest()->getClientIp() ?? 'unknown';
        $this->rateLimiter->recordLoginFailure($userBadge->getUserIdentifier(), $clientIp);
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(PasswordCredentials::class) || !$passport->hasBadge(UserBadge::class)) {
            return;
        }

        $userBadge = $passport->getBadge(UserBadge::class);
        if (!$userBadge instanceof UserBadge) {
            return;
        }

        $clientIp = $event->getRequest()->getClientIp() ?? 'unknown';
        $this->rateLimiter->resetLogin($userBadge->getUserIdentifier(), $clientIp);
    }

    public static function formatLockoutMessage(int $retryAfterSeconds): string
    {
        $minutes = max(1, (int) ceil($retryAfterSeconds / 60));

        return sprintf(
            'Zu viele fehlgeschlagene Anmeldeversuche. Bitte warten Sie ca. %d Min. und versuchen Sie es erneut.',
            $minutes,
        );
    }

    private function resolveClientIp(): string
    {
        $request = $this->requestStack->getMainRequest();

        return $request?->getClientIp() ?? 'unknown';
    }
}
