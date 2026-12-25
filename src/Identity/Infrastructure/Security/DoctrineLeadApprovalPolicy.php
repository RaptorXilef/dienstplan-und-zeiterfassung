<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

final readonly class DoctrineLeadApprovalPolicy implements LeadApprovalPolicyInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private UserRepositoryInterface $userRepository,
        private LeadApproverManagerInterface $leadApproverManager,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function isLeadApprovalRequiredForFacility(FacilityId $facilityId): bool
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);

        return $facility !== null
            && $facility->carrierId !== null
            && $facility->leadApprovalRequired;
    }

    public function isStaffLinkedToFacilityLead(FacilityId $facilityId, StaffId $staffId): bool
    {
        foreach ($this->userRepository->findByFacilityId($facilityId) as $user) {
            if ($user->highestRole() !== UserRole::Leitung) {
                continue;
            }

            $linkedStaffId = $user->getLinkedStaffId();
            if ($linkedStaffId !== null && $linkedStaffId->equals($staffId)) {
                return true;
            }
        }

        return false;
    }

    public function isUserFacilityLead(FacilityId $facilityId, UserId $requesterUserId): bool
    {
        $user = $this->userRepository->findById($requesterUserId);
        if ($user === null || $user->highestRole() !== UserRole::Leitung) {
            return false;
        }

        $userFacilityId = $user->getFacilityId();

        return $userFacilityId !== null && $userFacilityId->equals($facilityId);
    }

    public function requiresLeadApprovalForStaff(FacilityId $facilityId, StaffId $staffId): bool
    {
        if (!$this->isLeadApprovalRequiredForFacility($facilityId)) {
            return false;
        }

        return $this->isStaffLinkedToFacilityLead($facilityId, $staffId);
    }

    public function assignedApproverUserIds(FacilityId $facilityId): array
    {
        $summaries = $this->leadApproverManager->findActiveApproverSummaries($facilityId);

        return array_map(
            static fn (array $summary): UserId => UserId::fromString($summary['id']),
            $summaries,
        );
    }

    public function emergencyFallbackAdminUserIds(): array
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $adminIds = [];

        foreach ($this->userRepository->findAllOrdered() as $user) {
            if (!$user->isEffectivelyActive($now) || !$user->isSystemAdmin()) {
                continue;
            }

            $adminIds[] = $user->getId();
        }

        return $adminIds;
    }

    public function canActorApproveFacilityLeadRequest(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool
    {
        if (!$actor->isActive()) {
            return false;
        }

        if (!$this->isLeadApprovalRequiredForFacility($facilityId)) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        $role = $actor->highestRole();
        if ($role !== UserRole::Carrier && $role !== UserRole::RegionalLead) {
            return false;
        }

        $actorUserId = $actor->getActorUserId();
        foreach ($this->assignedApproverUserIds($facilityId) as $approverId) {
            if ($approverId->equals($actorUserId)) {
                return true;
            }
        }

        return false;
    }

    public function isEmergencyFallbackActive(FacilityId $facilityId): bool
    {
        return $this->isLeadApprovalRequiredForFacility($facilityId)
            && $this->assignedApproverUserIds($facilityId) === [];
    }

    public function canConfigureFacilityLeadApproval(AuthenticatedActorInterface $actor, FacilityId $facilityId): bool
    {
        if (!$actor->isActive()) {
            return false;
        }

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || $facility->carrierId === null) {
            return false;
        }

        if ($actor->isSystemAdmin()) {
            return true;
        }

        return $actor->highestRole() === UserRole::Carrier
            && $actor->carrierId()?->equals($facility->carrierId) === true;
    }
}
