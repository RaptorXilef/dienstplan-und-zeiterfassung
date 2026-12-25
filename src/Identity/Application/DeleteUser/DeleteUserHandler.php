<?php

declare(strict_types=1);

namespace App\Identity\Application\DeleteUser;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Contracts\Support\SupportTicketUserCleanupInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Storage\AvatarStorageService;

final readonly class DeleteUserHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private SecurityAuditLogger $auditLogger,
        private ?UserPasskeyRepositoryInterface $passkeyRepository = null,
        private UserManagementPolicy $userManagementPolicy = new UserManagementPolicy(),
        private ?KioskDeviceEnrollmentRepositoryInterface $kioskEnrollmentRepository = null,
        private ?AvatarStorageService $avatarStorage = null,
        private ?RegionalLeadScopeManagerInterface $regionalLeadScopeManager = null,
        private ?LeadApproverManagerInterface $leadApproverManager = null,
        private ?SupportTicketUserCleanupInterface $supportTicketCleanup = null,
    ) {
    }

    public function handle(DeleteUserCommand $command): void
    {
        $user = $this->userRepository->findById($command->targetUserId);
        if ($user === null) {
            throw new \InvalidArgumentException(sprintf('User "%s" was not found.', $command->targetUserId->toString()));
        }

        $targetFacility = $user->getFacilityId() !== null
            ? $this->facilityDirectory->findSummaryById($user->getFacilityId())
            : null;

        $this->userManagementPolicy->assertCanDeleteUser(
            actor: $command->actor,
            targetUser: $user,
            targetFacility: $targetFacility,
            activeSuperAdminCount: $this->userRepository->countActiveSuperAdmins(),
        );

        $deletedId = $user->getIdString();
        $deletedEmail = $user->getEmail();
        $deletedRole = $user->highestRole()->value;

        $deletedAvatarFilename = $user->getAvatarFilename();

        $this->passkeyRepository?->deleteAllForUser($user->getId());
        $this->kioskEnrollmentRepository?->deleteAllForUser($user->getId());
        $this->regionalLeadScopeManager?->clearAssignedFacilities($user->getId());
        $this->leadApproverManager?->clearForUser($user->getId());
        $this->supportTicketCleanup?->anonymizeReporter($user->getId());
        $this->supportTicketCleanup?->unassignAdmin($user->getId(), clearResolvedBy: true);
        $this->userRepository->delete($user);
        $this->avatarStorage?->delete($deletedAvatarFilename);
        $this->avatarStorage?->deleteAllForUser($user->getId());

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::UserDeleted,
            targetType: 'user',
            targetId: $deletedId,
            metadata: [
                'email' => $deletedEmail,
                'role' => $deletedRole,
            ],
        );
    }
}
