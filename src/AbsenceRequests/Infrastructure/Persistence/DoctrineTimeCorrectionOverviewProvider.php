<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence;

use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Application\Support\WorkspaceAbsenceSupport;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\AbsenceRequests\TimeCorrectionOverviewProviderInterface;
use App\Contracts\AbsenceRequests\TimeCorrectionOverviewView;
use App\Contracts\AbsenceRequests\TimeCorrectionSummaryDto;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\FacilityId;

final readonly class DoctrineTimeCorrectionOverviewProvider implements TimeCorrectionOverviewProviderInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private TimeCorrectionRequestRepositoryInterface $timeCorrectionRepository,
        private WorkspaceAbsenceSupport $workspaceSupport,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
    ) {
    }

    public function loadForActor(FacilityId $facilityId, AuthenticatedActorInterface $actor): TimeCorrectionOverviewView
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || !$this->accessPolicy->isWithinTenantScope($actor, $facility)) {
            return TimeCorrectionOverviewView::empty();
        }

        $canSubmitOwn = $this->accessPolicy->canSubmitOwn($actor, $facility);
        $canDecideAny = $this->accessPolicy->canDecideAnyTimeCorrection($actor, $facility);

        if (!$facility->timeTrackingEnabled || (!$canSubmitOwn && !$canDecideAny)) {
            return new TimeCorrectionOverviewView(
                timeTrackingEnabled: $facility->timeTrackingEnabled,
                canSubmitOwn: $canSubmitOwn,
                canDecideAny: $canDecideAny,
                ownRequests: [],
                pendingForManagement: [],
            );
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        $ownEntities = ($canSubmitOwn && $linkedStaffId !== null)
            ? $this->timeCorrectionRepository->findByFacilityAndStaff($facilityId, $linkedStaffId)
            : [];
        $allFacilityEntities = $canDecideAny
            ? $this->timeCorrectionRepository->findByFacility($facilityId)
            : [];

        $years = [$facility->planningYear];
        foreach ($ownEntities as $entity) {
            $years[] = (int) $entity->getWorkDate()->format('Y');
        }
        foreach ($allFacilityEntities as $entity) {
            $years[] = (int) $entity->getWorkDate()->format('Y');
        }
        $years = array_values(array_unique($years));

        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($this->facilityDirectory->findAreasByFacilityId($facilityId) as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($this->workspaceSupport->loadSnapshotsForYears($facilityId, $years) as $snapshot) {
            foreach ($snapshot->staffMembers as $member) {
                $staffById[$member->id->toString()] = $member;
            }
        }

        $ownRequests = array_map(
            fn (TimeCorrectionRequestEntity $entity): TimeCorrectionSummaryDto => $this->mapEntity($entity, $staffById, $areaNamesById),
            $ownEntities,
        );

        $pendingForManagement = [];
        foreach ($allFacilityEntities as $entity) {
            if ($entity->getStatus() !== TimeCorrectionRequestStatus::Pending) {
                continue;
            }

            $staff = $staffById[$entity->getStaffIdString()] ?? null;
            $requiresLeadApproval = $this->leadApprovalPolicy?->requiresLeadApprovalForStaff($facility->id, $entity->getStaffId()) ?? false;
            $canDecide = $this->accessPolicy->canDecideTimeCorrectionForStaff($actor, $facility, $staff?->areaId, $entity->getStaffId());
            if (!$canDecide) {
                if (!$requiresLeadApproval || !$this->accessPolicy->canDecideTimeCorrectionForStaff($actor, $facility, $staff?->areaId, null)) {
                    continue;
                }
            }

            $pendingForManagement[] = $this->mapEntity($entity, $staffById, $areaNamesById, $canDecide, $requiresLeadApproval);
        }

        return new TimeCorrectionOverviewView(
            timeTrackingEnabled: $facility->timeTrackingEnabled,
            canSubmitOwn: $canSubmitOwn,
            canDecideAny: $canDecideAny,
            ownRequests: $ownRequests,
            pendingForManagement: $pendingForManagement,
        );
    }

    /**
     * @param array<string, StaffMemberRecord> $staffById
     * @param array<string, string>            $areaNamesById
     */
    private function mapEntity(
        TimeCorrectionRequestEntity $entity,
        array $staffById,
        array $areaNamesById,
        bool $canDecide = true,
        bool $requiresLeadApproval = false,
    ): TimeCorrectionSummaryDto {
        $staff = $staffById[$entity->getStaffIdString()] ?? null;
        $areaName = $staff?->areaId !== null ? ($areaNamesById[$staff->areaId->toString()] ?? null) : null;

        return new TimeCorrectionSummaryDto(
            id: $entity->getId(),
            staffId: $entity->getStaffIdString(),
            staffDisplayName: $staff !== null ? $staff->displayName : 'Unbekannter Mitarbeiter',
            areaName: $areaName,
            workDateIso: $entity->getWorkDateIso(),
            workDateLabel: $entity->getWorkDate()->format('d.m.Y'),
            proposedTimeRange: $entity->getProposedTimeRangeFormatted(),
            proposedBreakMinutes: $entity->getProposedBreakMinutes(),
            reason: $entity->getReason(),
            statusValue: $entity->getStatus()->value,
            statusLabel: $entity->getStatus()->label(),
            decidedByDisplayName: $entity->getDecidedByDisplayName(),
            decisionReason: $entity->getDecisionReason(),
            decidedAtLabel: $entity->getDecidedAt()?->format('d.m.Y H:i'),
            createdAtLabel: $entity->getCreatedAt()->format('d.m.Y H:i'),
            proposedEndsNextDay: $entity->isProposedEndsNextDay(),
            canDecide: $canDecide,
            requiresLeadApproval: $requiresLeadApproval,
        );
    }
}
