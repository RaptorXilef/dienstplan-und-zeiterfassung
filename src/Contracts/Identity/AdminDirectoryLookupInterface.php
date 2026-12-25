<?php

declare(strict_types=1);

namespace App\Contracts\Identity;

use App\SharedKernel\Domain\UserId;

interface AdminDirectoryLookupInterface
{
    /**
     * Returns all effectively active ROLE_ADMIN and ROLE_SUPER_ADMIN accounts.
     *
     * @return list<AdminAccountSummary>
     */
    public function findActiveAdmins(): array;

    /**
     * Returns a map of userId (string) => displayName for existing accounts.
     *
     * @param list<string> $userIds
     *
     * @return array<string, string>
     */
    public function findDisplayNamesByIds(array $userIds): array;

    public function isEffectivelyActiveUser(UserId $userId): bool;
}
