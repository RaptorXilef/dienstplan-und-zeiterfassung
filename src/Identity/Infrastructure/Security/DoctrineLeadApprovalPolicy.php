<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrineLeadApprovalPolicy implements LeadApprovalPolicyInterface, ResetInterface
{
    /** @var array<string, bool> */
    private array $facilityRequiresLeadCache = [];

    /** @var array<string, array<string, true>> */
    private array $facilityLeadStaffIdsCache = [];

    /** @var array<string, list<UserId>> */
    private array $assignedApproverIdsCache = [];

    public function __construct(
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly UserRepositoryInterface $userRepository,
        private readonly LeadApproverManagerInterface $leadApproverManager,
        private readonly ?ClockInterface $clock = null,
        private readonly ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
    ) {
    }

    public function reset(): void
    {
        $this->facilityRequiresLeadCache = [];
        $this->facilityLeadStaffIdsCache = [];
        $this->assignedApproverIdsCache = [];
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    public function isLeadApprovalRequiredForFacility(FacilityId $facilityId): bool
    {
        $key = $facilityId->toString();
        if (array_key_exists($key, $this->facilityRequiresLeadCache)) {
            return $this->facilityRequiresLeadCache[$key];
        }

        $facility = $this->facilityDirectory->findSummaryById($facilityId);

        return $this->facilityRequiresLeadCache[$key] = $facility !== null
            && $facility->carrierId !== null
            && $facility->leadApprovalRequired;
    }

    private function isStaffLinkedToFacilityLead(FacilityId $facilityId, StaffId $staffId): bool
    {
        $key = $facilityId->toString();
        if (!array_key_exists($key, $this->facilityLeadStaffIdsCache)) {
            /** @var array<string, true> $leadStaffIds */
            $leadStaffIds = [];
            foreach ($this->userRepository->findByFacilityId($facilityId) as $user) {
                if ($user->highestRole() !== UserRole::Leitung) {
                    continue;
                }

                $linkedStaffId = $user->getLinkedStaffId();
                if ($linkedStaffId !== null) {
                    $leadStaffIds[$linkedStaffId->toString()] = true;
                }
            }

            $this->facilityLeadStaffIdsCache[$key] = $leadStaffIds;
        }

        return isset($this->facilityLeadStaffIdsCache[$key][$staffId->toString()]);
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
        $key = $facilityId->toString();
        if (array_key_exists($key, $this->assignedApproverIdsCache)) {
            return $this->assignedApproverIdsCache[$key];
        }

        $summaries = $this->leadApproverManager->findActiveApproverSummaries($facilityId);

        return $this->assignedApproverIdsCache[$key] = array_map(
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

        $role = $actor->highestRole();
        if ($actor->carrierId()?->equals($facility->carrierId) !== true) {
            return false;
        }

        if ($role === UserRole::Carrier) {
            return true;
        }

        return $role === UserRole::RegionalLead
            && ($this->regionalLeadScopeLookup?->isFacilityAssigned($actor->getActorUserId(), $facilityId) ?? false);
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
        /** @var array<string, true> $assignedRegionalFacilityMap */
        $assignedRegionalFacilityMap = [];
        if ($role === UserRole::RegionalLead && $this->regionalLeadScopeLookup !== null) {
            foreach ($this->regionalLeadScopeLookup->findAssignedFacilityIds($actor->getActorUserId()) as $assignedId) {
                $assignedRegionalFacilityMap[$assignedId->toString()] = true;
            }
        }

        /** @var list<FacilityId> $candidateApproveFacilityIds */
        $candidateApproveFacilityIds = [];
        foreach ($facilityIds as $facilityId) {
            $fid = $facilityId->toString();
            $summary = $summariesById[$fid] ?? null;
            if ($summary === null || $summary->carrierId === null) {
                continue;
            }

            $sameCarrier = $actorCarrierId?->equals($summary->carrierId) === true;
            $canConfigure = $isSystemAdmin
                || ($role === UserRole::Carrier && $sameCarrier)
                || ($role === UserRole::RegionalLead && $sameCarrier && isset($assignedRegionalFacilityMap[$fid]));

            $canApprove = false;
            if ($summary->leadApprovalRequired) {
                if ($isSystemAdmin) {
                    $canApprove = true;
                } elseif (($role === UserRole::Carrier || $role === UserRole::RegionalLead) && $sameCarrier) {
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
