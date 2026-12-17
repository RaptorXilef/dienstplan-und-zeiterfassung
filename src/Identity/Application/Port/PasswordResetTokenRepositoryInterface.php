<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\PasswordResetTokenEntity;
use App\SharedKernel\Domain\UserId;

interface PasswordResetTokenRepositoryInterface
{
    public function findValidByTokenHash(string $tokenHash, \DateTimeImmutable $now): ?PasswordResetTokenEntity;

    public function invalidateOpenTokensForUser(UserId $userId, \DateTimeImmutable $usedAt): void;

    public function save(PasswordResetTokenEntity $token): void;

    public function deleteAllForUser(UserId $userId): int;

    public function deleteExpired(\DateTimeImmutable $before): int;
}
