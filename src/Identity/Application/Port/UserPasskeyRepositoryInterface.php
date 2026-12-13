<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\SharedKernel\Domain\UserId;

interface UserPasskeyRepositoryInterface
{
    public function findById(string $id): ?UserPasskeyEntity;

    /**
     * @return list<UserPasskeyEntity>
     */
    public function findByUserId(UserId $userId): array;

    public function countByUserId(UserId $userId): int;

    public function findByCredentialIdHash(string $credentialIdHash): ?UserPasskeyEntity;

    public function save(UserPasskeyEntity $passkey): void;

    public function delete(UserPasskeyEntity $passkey): void;

    public function deleteAllForUser(UserId $userId): int;
}
