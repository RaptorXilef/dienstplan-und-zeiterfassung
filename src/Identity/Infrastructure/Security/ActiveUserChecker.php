<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ClockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class ActiveUserChecker implements UserCheckerInterface
{
    public function __construct(
        private ?ClockInterface $clock = null,
        private AccountLifecyclePolicy $lifecyclePolicy = new AccountLifecyclePolicy(),
    ) {
    }

    public function checkPreAuth(UserInterface $user): void
    {
        $this->assertEffectivelyActive($user);
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        $this->assertEffectivelyActive($user);
    }

    private function assertEffectivelyActive(UserInterface $user): void
    {
        if (!$user instanceof UserEntity) {
            return;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (!$user->isEffectivelyActive($now)) {
            throw new CustomUserMessageAccountStatusException($this->lifecyclePolicy->inactiveBlockMessage(accessEndDate: $user->getAccessEndDate(), anonymizedAt: $user->getAnonymizedAt(), now: $now));
        }
    }
}
