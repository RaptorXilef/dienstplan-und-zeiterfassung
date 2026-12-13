<?php

declare(strict_types=1);

namespace App\Identity\Application\CreateUser;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\IdGeneratorInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class CreateUserHandler
{
    public const int MIN_PASSWORD_LENGTH = 10;

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private IdGeneratorInterface $idGenerator,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function handle(CreateUserCommand $command): UserEntity
    {
        $normalizedEmail = UserEntity::normalizeEmail($command->email);

        if (mb_strlen($command->plainPassword) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Password must be at least %d characters long.', self::MIN_PASSWORD_LENGTH));
        }

        if ($this->userRepository->findByEmail($normalizedEmail) !== null) {
            throw new \InvalidArgumentException(sprintf('A user account with email "%s" already exists.', $normalizedEmail));
        }

        if ($command->role->isFacilityScoped()) {
            if ($command->facilityId === null) {
                throw new \InvalidArgumentException(sprintf('Role "%s" requires a facilityId.', $command->role->value));
            }

            if ($this->facilityDirectory->findSummaryById($command->facilityId) === null) {
                throw new \InvalidArgumentException(sprintf('Facility "%s" does not exist.', $command->facilityId->toString()));
            }

            if ($command->role === UserRole::Planer && $command->allowedAreaIds !== []) {
                $validAreaIds = [];
                foreach ($this->facilityDirectory->findAreasByFacilityId($command->facilityId) as $area) {
                    $validAreaIds[$area->id->toString()] = true;
                }

                foreach ($command->allowedAreaIds as $allowedAreaId) {
                    if (!isset($validAreaIds[$allowedAreaId->toString()])) {
                        throw new \InvalidArgumentException(sprintf('Area "%s" does not belong to facility "%s".', $allowedAreaId->toString(), $command->facilityId->toString()));
                    }
                }
            }
        }

        $user = new UserEntity(
            id: $this->idGenerator->generateUserId(),
            email: $normalizedEmail,
            displayName: $command->displayName,
            passwordHash: 'pending',
            role: $command->role,
            facilityId: $command->facilityId,
            linkedStaffId: $command->linkedStaffId,
            allowedAreaIds: $command->allowedAreaIds,
            isActive: $command->isActive,
        );

        $user->setPasswordHash($this->passwordHasher->hashPassword($user, $command->plainPassword));
        $this->userRepository->save($user);

        return $user;
    }
}
