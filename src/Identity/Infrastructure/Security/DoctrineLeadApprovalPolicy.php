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

    private function isStaffLinkedToFacilityLead(FacilityId $facilityId, StaffId $staffId): bool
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

    public function evaluatePermissionsForFacilities(AuthenticatedActorInterface $actor, array $facilityIds): array
    {
        if ($facilityIds === []) {
            return [];
        }

        /** @var array<string, array{canApprove: bool, canConfigure: bool}> $result */
        $result = [];
        foreach ($facilityIds as $facilityId) {
            $result[$facilityId->toString()] = ['canApprove' => false, 'canConfigure' => false];
        }

        if (!$actor->isActive()) {
            return $result;
        }

        $summariesById = [];
        foreach ($this->facilityDirectory->findAllSummaries() as $summary) {
            $summariesById[$summary->id->toString()] = $summary;
        }

        $role = $actor->highestRole();
        $isSystemAdmin = $actor->isSystemAdmin();
        $actorCarrierId = $actor->carrierId();

        /** @var list<FacilityId> $candidateApproveFacilityIds */
        $candidateApproveFacilityIds = [];
        foreach ($facilityIds as $facilityId) {
            $fid = $facilityId->toString();
            $summary = $summariesById[$fid] ?? null;
            if ($summary === null || $summary->carrierId === null) {
                continue;
            }

            $canConfigure = $isSystemAdmin
                || ($role === UserRole::Carrier && $actorCarrierId?->equals($summary->carrierId) === true);

            $canApprove = false;
            if ($summary->leadApprovalRequired) {
                if ($isSystemAdmin) {
                    $canApprove = true;
                } elseif (
                    ($role === UserRole::Carrier || $role === UserRole::RegionalLead)
                    && $actorCarrierId?->equals($summary->carrierId) === true
                ) {
                    $candidateApproveFacilityIds[] = $facilityId;
                }
            }

            $result[$fid] = [
                'canApprove' => $canApprove,
                'canConfigure' => $canConfigure,
            ];
        }

        if ($candidateApproveFacilityIds !== []) {
            $approvedFacilityIds = $this->leadApproverManager->findActiveApproverFacilityIdsForUser(
                $actor->getActorUserId(),
                $candidateApproveFacilityIds,
            );
            foreach ($approvedFacilityIds as $approvedFacilityId) {
                if (isset($result[$approvedFacilityId])) {
                    $result[$approvedFacilityId]['canApprove'] = true;
                }
            }
        }

        return $result;
    }
}
