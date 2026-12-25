<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Identity\AdminAccountSummary;
use App\Contracts\Identity\AdminDirectoryLookupInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineAdminDirectoryLookup implements AdminDirectoryLookupInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function findActiveAdmins(): array
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $admins = [];

        foreach ($this->userRepository->findAllOrdered() as $user) {
            if (!$user->isEffectivelyActive($now) || !$user->isSystemAdmin()) {
                continue;
            }

            $admins[] = new AdminAccountSummary(
                userId: $user->getId(),
                displayName: $user->getDisplayName(),
                role: $user->highestRole(),
                isFictionalEmail: $user->isFictionalEmail(),
            );
        }

        return $admins;
    }

    public function findDisplayNamesByIds(array $userIds): array
    {
        $uniqueIds = [];
        foreach ($userIds as $userId) {
            $trimmed = trim($userId);
            if ($trimmed !== '') {
                $uniqueIds[$trimmed] = true;
            }
        }

        if ($uniqueIds === []) {
            return [];
        }

        $map = [];
        foreach ($this->userRepository->findAllOrdered() as $user) {
            $idString = $user->getIdString();
            if (isset($uniqueIds[$idString])) {
                $map[$idString] = $user->getDisplayName();
            }
        }

        return $map;
    }

    public function isEffectivelyActiveUser(UserId $userId): bool
    {
        $user = $this->userRepository->findById($userId);
        if ($user === null) {
            return false;
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $user->isEffectivelyActive($now);
    }
}
