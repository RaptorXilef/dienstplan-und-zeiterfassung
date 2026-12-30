<?php

declare(strict_types=1);

namespace App\Facility\Application\LeadApproval;

use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\UserId;

final readonly class UpdateFacilityLeadApprovalSettingsHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private LeadApproverManagerInterface $leadApproverManager,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private ?RegionalLeadScopeLookupInterface $regionalLeadScopeLookup = null,
    ) {
    }

    public function handle(UpdateFacilityLeadApprovalSettingsCommand $command): FacilityEntity
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $actor = $command->actor;
        $carrierId = $facility->getCarrierId();
        if ($carrierId === null) {
            if (!$actor->isActive() || !$actor->isSystemAdmin()) {
                throw LeadApprovalConfigurationForbiddenException::forActor();
            }
            if ($command->leadApprovalRequired || $command->approverUserIds !== []) {
                throw new \InvalidArgumentException('Die Freigabepflicht fuer Einrichtungsleitungen kann fuer eigenstaendige Einrichtungen ohne Organisation nicht aktiviert werden.');
            }

            $facility->setLeadApprovalRequired(false);
            $this->facilityRepository->save($facility);
            $this->leadApproverManager->clearForFacility($facility->getId());

            return $facility;
        }

        $isAllowedActor = $this->leadApprovalPolicy?->canConfigureFacilityLeadApproval($actor, $command->facilityId) ?? $actor->isActive() && ($actor->isSystemAdmin() || $actor->carrierId()?->equals($carrierId) === true && ($actor->highestRole() === UserRole::Carrier || $actor->highestRole() === UserRole::RegionalLead && ($this->regionalLeadScopeLookup?->isFacilityAssigned($actor->getActorUserId(), $command->facilityId) ?? false)));

        if (!$isAllowedActor) {
            throw LeadApprovalConfigurationForbiddenException::forActor();
        }

        /** @var array<string, UserId> $deduped */
        $deduped = [];
        foreach ($command->approverUserIds as $userId) {
            $deduped[$userId->toString()] = $userId;
        }
        $normalizedApproverIds = array_values($deduped);

        $eligibleCandidates = $this->leadApproverManager->findEligibleApproverCandidates($facility->getId());
        /** @var array<string, true> $eligibleMap */
        $eligibleMap = [];
        foreach ($eligibleCandidates as $candidate) {
            $eligibleMap[$candidate['id']] = true;
        }

        foreach ($normalizedApproverIds as $approverId) {
            if (!isset($eligibleMap[$approverId->toString()])) {
                throw new \InvalidArgumentException('Mindestens eine ausgewaehlte Person ist nicht aktiv oder nicht als Freigeber fuer diese Einrichtung berechtigt.');
            }
        }

        if ($command->leadApprovalRequired && $normalizedApproverIds === []) {
            throw new \InvalidArgumentException('Fuer eine aktive Freigabepflicht muss mindestens eine berechtigte Person als Freigeber ausgewaehlt werden.');
        }

        $previousRequired = $facility->isLeadApprovalRequired();
        $previousApproverIds = array_map(
            static fn (UserId $id): string => $id->toString(),
            $this->leadApproverManager->findPersistedApproverUserIds($facility->getId()),
        );
        $newApproverIds = array_map(
            static fn (UserId $id): string => $id->toString(),
            $normalizedApproverIds,
        );

        $facility->setLeadApprovalRequired($command->leadApprovalRequired);
        $this->facilityRepository->save($facility);
        $this->leadApproverManager->replaceApprovers($facility->getId(), $normalizedApproverIds);

        $this->auditRecorder?->recordAuditEvent(
            actor: $actor,
            action: 'facility.lead_approval_settings_updated',
            targetType: 'facility',
            targetId: $facility->getIdString(),
            metadata: [
                'facility_id' => $facility->getIdString(),
                'lead_approval_required' => $facility->isLeadApprovalRequired(),
                'approver_user_ids' => $newApproverIds,
                'previous_required' => $previousRequired,
                'previous_approver_user_ids' => $previousApproverIds,
            ],
        );

        return $facility;
    }
}
