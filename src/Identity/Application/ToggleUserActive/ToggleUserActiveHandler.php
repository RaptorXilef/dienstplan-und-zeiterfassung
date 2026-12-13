<?php

declare(strict_types=1);

namespace App\Identity\Application\ToggleUserActive;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;

final readonly class ToggleUserActiveHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private SecurityAuditLogger $auditLogger,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
    ) {
    }

    public function handle(ToggleUserActiveCommand $command): UserEntity
    {
        $user = $this->userRepository->findById($command->targetUserId);
        if ($user === null) {
            throw new \InvalidArgumentException(sprintf('User "%s" was not found.', $command->targetUserId->toString()));
        }

        $targetFacility = $user->getFacilityId() !== null
            ? $this->facilityDirectory->findSummaryById($user->getFacilityId())
            : null;

        $this->userManagementPolicy->assertCanToggleActive(
            actor: $command->actor,
            targetUser: $user,
            targetFacility: $targetFacility,
            desiredActive: $command->active,
            activeSuperAdminCount: $this->userRepository->countActiveSuperAdmins(),
        );

        if ($command->active) {
            $user->activate();
        } else {
            $user->deactivate();
        }

        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $command->actor,
            action: $command->active ? SecurityAuditAction::UserActivated : SecurityAuditAction::UserDeactivated,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'email' => $user->getEmail(),
                'role' => $user->highestRole()->value,
                'active' => $command->active,
            ],
        );

        return $user;
    }
}
