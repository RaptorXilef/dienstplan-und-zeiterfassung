<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineUserRepository implements UserRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function findById(UserId $id): ?UserEntity
    {
        return $this->entityManager->find(UserEntity::class, $id->toString());
    }

    public function findByEmail(string $email): ?UserEntity
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        /** @var UserEntity|null $user */
        $user = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.email = :email')
            ->setParameter('email', $normalized)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    public function findByPendingEmailTokenHash(string $tokenHash): ?UserEntity
    {
        $trimmed = trim($tokenHash);
        if ($trimmed === '') {
            return null;
        }

        /** @var UserEntity|null $user */
        $user = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.pendingEmailTokenHash = :tokenHash')
            ->setParameter('tokenHash', $trimmed)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    public function findActiveByPendingEmail(string $email, \DateTimeImmutable $now): ?UserEntity
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        /** @var UserEntity|null $user */
        $user = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.pendingEmail = :pendingEmail')
            ->andWhere('u.pendingEmailExpiresAt > :now')
            ->setParameter('pendingEmail', $normalized)
            ->setParameter('now', $now)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $user;
    }

    public function findByFacilityId(FacilityId $facilityId): array
    {
        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityId->toString())
            ->orderBy('u.displayName', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findByFacilityIds(array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        $idStrings = array_map(
            static fn (FacilityId $facilityId): string => $facilityId->toString(),
            $facilityIds,
        );

        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.facilityId IN (:facilityIds)')
            ->setParameter('facilityIds', $idStrings)
            ->orderBy('u.displayName', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findByFacilityAndLinkedStaffIds(FacilityId $facilityId, array $staffIds): array
    {
        if ($staffIds === []) {
            return [];
        }

        $staffIdStrings = array_values(array_unique(array_map(
            static fn (StaffId $staffId): string => $staffId->toString(),
            $staffIds,
        )));

        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.facilityId = :facilityId')
            ->andWhere('u.linkedStaffId IN (:staffIds)')
            ->andWhere('u.isActive = true')
            ->setParameter('facilityId', $facilityId->toString())
            ->setParameter('staffIds', $staffIdStrings)
            ->orderBy('u.displayName', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findByCarrierId(CarrierId $carrierId): array
    {
        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.carrierId = :carrierId')
            ->setParameter('carrierId', $carrierId->toString())
            ->orderBy('u.displayName', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findAllOrdered(): array
    {
        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->orderBy('u.displayName', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function findAllWithEncryptedTotpSecret(): array
    {
        /** @var list<UserEntity> $users */
        $users = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.totpSecretEncrypted IS NOT NULL')
            ->orderBy('u.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function countActiveSuperAdmins(): int
    {
        /** @var list<UserEntity> $activeUsers */
        $activeUsers = $this->entityManager
            ->createQueryBuilder()
            ->select('u')
            ->from(UserEntity::class, 'u')
            ->where('u.isActive = true')
            ->getQuery()
            ->getResult();

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $count = 0;
        foreach ($activeUsers as $user) {
            if ($user->highestRole() === UserRole::SuperAdmin && $user->isEffectivelyActive($now)) {
                ++$count;
            }
        }

        return $count;
    }

    public function clearPermissionGroup(string $permissionGroupId): void
    {
        $this->entityManager
            ->createQueryBuilder()
            ->update(UserEntity::class, 'u')
            ->set('u.permissionGroup', ':nullValue')
            ->where('IDENTITY(u.permissionGroup) = :groupId')
            ->setParameter('nullValue', null)
            ->setParameter('groupId', $permissionGroupId)
            ->getQuery()
            ->execute();
    }

    public function save(UserEntity $user): void
    {
        $this->entityManager->persist($user);
        $this->entityManager->flush();
    }

    public function delete(UserEntity $user): void
    {
        $this->entityManager->remove($user);
        $this->entityManager->flush();
    }
}
