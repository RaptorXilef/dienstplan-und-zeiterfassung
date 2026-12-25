<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\StaffManagement\Application\StaffMemberNotFoundException;

final readonly class CreateStaffSecondmentHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private StaffSecondmentRepositoryInterface $secondmentRepository,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private SecurityAuditRecorderInterface $auditRecorder,
        private StaffMobilityPolicy $mobilityPolicy = new StaffMobilityPolicy(),
    ) {
    }

    public function handle(CreateStaffSecondmentCommand $command): StaffSecondmentRecord
    {
        $startDateIso = trim($command->startDateIso);
        $endDateIso = trim($command->endDateIso);

        if (!StaffSecondmentRecord::isValidIsoDate($startDateIso)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Startdatum "%s" (erwartet JJJJ-MM-TT).', $startDateIso));
        }

        if (!StaffSecondmentRecord::isValidIsoDate($endDateIso)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Enddatum "%s" (erwartet JJJJ-MM-TT).', $endDateIso));
        }

        if ($startDateIso > $endDateIso) {
            throw new \InvalidArgumentException(sprintf('Startdatum (%s) darf nicht nach dem Enddatum (%s) liegen.', $startDateIso, $endDateIso));
        }

        $sourceFacility = $this->facilityDirectory->findSummaryById($command->sourceFacilityId);
        if ($sourceFacility === null) {
            throw new \InvalidArgumentException(sprintf('Quell-Einrichtung "%s" wurde nicht gefunden.', $command->sourceFacilityId->toString()));
        }

        $targetFacility = $this->facilityDirectory->findSummaryById($command->targetFacilityId);
        if ($targetFacility === null) {
            throw new \InvalidArgumentException(sprintf('Ziel-Einrichtung "%s" wurde nicht gefunden.', $command->targetFacilityId->toString()));
        }

        $this->mobilityPolicy->assertCanManageBetween($command->actor, $sourceFacility, $targetFacility);

        $carrierId = $sourceFacility->carrierId;
        if ($carrierId === null) {
            throw new StaffMobilityAccessDeniedException('Abordnungen erfordern einen gemeinsamen Traeger.');
        }

        if ($command->targetAreaId !== null) {
            $this->assertAreaBelongsToFacility($targetFacility->id, $command->targetAreaId);
        }

        $startYear = (int) substr($startDateIso, 0, 4);
        $sourceSnapshot = $this->workspaceRepository->load($sourceFacility->id, $startYear)
            ?? $this->workspaceRepository->load($sourceFacility->id, $sourceFacility->planningYear);

        if ($sourceSnapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($sourceFacility->id, $startYear);
        }

        $sourceStaff = null;
        foreach ($sourceSnapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $sourceStaff = $member;
                break;
            }
        }

        if ($sourceStaff === null) {
            throw StaffMemberNotFoundException::withId($command->staffId);
        }

        if (!$sourceStaff->isActive) {
            throw new \InvalidArgumentException('Inaktive Mitarbeitende koennen nicht abgeordnet werden.');
        }

        if ($sourceStaff->entryDate !== null && $sourceStaff->entryDate > $startDateIso) {
            throw new \InvalidArgumentException(sprintf('Das Startdatum der Abordnung (%s) liegt vor dem Eintrittsdatum (%s).', $startDateIso, $sourceStaff->entryDate));
        }

        if ($sourceStaff->exitDate !== null && $sourceStaff->exitDate < $endDateIso) {
            throw new \InvalidArgumentException(sprintf('Das Enddatum der Abordnung (%s) liegt nach dem Austrittsdatum (%s).', $endDateIso, $sourceStaff->exitDate));
        }

        if ($this->secondmentRepository->hasOverlappingActiveSecondment($sourceStaff->id, $startDateIso, $endDateIso)) {
            throw new \InvalidArgumentException('Fuer diesen Mitarbeiter existiert im gewaehlten Zeitraum bereits eine ueberschneidende aktive Abordnung.');
        }

        $record = new StaffSecondmentRecord(
            id: $this->idGenerator->generateUuidV7(),
            carrierId: $carrierId->toString(),
            staffId: $sourceStaff->id->toString(),
            sourceFacilityId: $sourceFacility->id->toString(),
            targetFacilityId: $targetFacility->id->toString(),
            startDate: $startDateIso,
            endDate: $endDateIso,
            createdByUserId: $command->actor->getActorUserId()->toString(),
            createdAt: $this->clock->now(),
            targetAreaId: $command->targetAreaId?->toString(),
            note: $command->note,
        );

        $this->secondmentRepository->save($record);

        $this->auditRecorder->recordAuditEvent(
            actor: $command->actor,
            action: 'staff.secondment_created',
            targetType: 'staff_secondment',
            targetId: $record->id,
            metadata: [
                'carrier_id' => $carrierId->toString(),
                'staff_id' => $sourceStaff->id->toString(),
                'source_facility_id' => $sourceFacility->id->toString(),
                'source_facility_name' => $sourceFacility->name,
                'target_facility_id' => $targetFacility->id->toString(),
                'target_facility_name' => $targetFacility->name,
                'target_area_id' => $record->targetAreaId,
                'start_date' => $record->startDate,
                'end_date' => $record->endDate,
            ],
        );

        return $record;
    }

    private function assertAreaBelongsToFacility(FacilityId $facilityId, AreaId $areaId): void
    {
        foreach ($this->facilityDirectory->findAreasByFacilityId($facilityId) as $area) {
            if ($area->id->equals($areaId)) {
                return;
            }
        }

        throw new \InvalidArgumentException(sprintf('Der gewaehlte Ziel-Bereich "%s" gehoert nicht zur Ziel-Einrichtung.', $areaId->toString()));
    }
}
