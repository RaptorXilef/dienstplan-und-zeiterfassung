<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\StaffUserTransferPortInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\StaffTransferRecord;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\StaffManagement\Application\StaffMemberNotFoundException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class TransferStaffMemberHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private StaffTransferRepositoryInterface $transferRepository,
        private StaffSecondmentRepositoryInterface $secondmentRepository,
        private StaffUserTransferPortInterface $userTransferPort,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private SecurityAuditRecorderInterface $auditRecorder,
        private StaffMobilityPolicy $mobilityPolicy = new StaffMobilityPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?EntityManagerInterface $entityManager = null,
    ) {
    }

    public function handle(TransferStaffMemberCommand $command): TransferStaffMemberResult
    {
        $effectiveDateIso = trim($command->effectiveDateIso);
        if (!StaffTransferRecord::isValidIsoDate($effectiveDateIso)) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Stichtag "%s" (erwartet JJJJ-MM-TT).', $effectiveDateIso));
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
            throw new StaffMobilityAccessDeniedException('Versetzungen erfordern einen gemeinsamen Traeger.');
        }

        if ($command->targetAreaId !== null) {
            $this->assertAreaBelongsToFacility($targetFacility->id, $command->targetAreaId);
        }

        $effectiveYear = (int) substr($effectiveDateIso, 0, 4);
        $sourceSnapshot = $this->workspaceRepository->load($sourceFacility->id, $effectiveYear);
        if ($sourceSnapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($sourceFacility->id, $effectiveYear);
        }

        $targetSnapshot = $this->workspaceRepository->load($targetFacility->id, $effectiveYear);
        if ($targetSnapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($targetFacility->id, $effectiveYear);
        }

        $sourceStaff = null;
        foreach ($sourceSnapshot->staffMembers as $member) {
            if ($member->id->equals($command->sourceStaffId)) {
                $sourceStaff = $member;
                break;
            }
        }

        if ($sourceStaff === null) {
            throw StaffMemberNotFoundException::withId($command->sourceStaffId);
        }

        if ($sourceStaff->entryDate !== null && $effectiveDateIso <= $sourceStaff->entryDate) {
            throw new \InvalidArgumentException(sprintf('Der Stichtag (%s) muss nach dem Eintrittsdatum (%s) liegen.', $effectiveDateIso, $sourceStaff->entryDate));
        }

        if ($sourceStaff->exitDate !== null && $sourceStaff->exitDate < $effectiveDateIso) {
            throw new \InvalidArgumentException(sprintf('Der Mitarbeiter hat die Quell-Einrichtung bereits zum %s verlassen.', $sourceStaff->exitDate));
        }

        $existingTransfer = $this->transferRepository->findByStaffId($sourceStaff->id);
        if ($existingTransfer !== null && $existingTransfer->sourceStaffId === $sourceStaff->id->toString()) {
            throw new \InvalidArgumentException('Fuer diesen Mitarbeiter wurde bereits eine dauerhafte Versetzung durchgefuehrt.');
        }

        $conflictingSecondments = $this->secondmentRepository->findActiveForStaffInRange(
            staffId: $sourceStaff->id,
            fromIso: $effectiveDateIso,
            toIso: '9999-12-31',
        );
        if ($conflictingSecondments !== []) {
            throw new \InvalidArgumentException('Es besteht noch eine aktive Abordnung am oder nach dem Stichtag. Bitte beenden oder stornieren Sie die Abordnung zuerst.');
        }

        $utc = new \DateTimeZone('UTC');
        $previousDayIso = (new \DateTimeImmutable($effectiveDateIso.' 00:00:00', $utc))
            ->modify('-1 day')
            ->format('Y-m-d');

        $closedSourceStaff = $sourceStaff->withExitDate($previousDayIso);

        $nextTargetSortOrder = 0;
        foreach ($targetSnapshot->staffMembers as $existingTargetMember) {
            if ($existingTargetMember->sortOrder >= $nextTargetSortOrder) {
                $nextTargetSortOrder = $existingTargetMember->sortOrder + 1;
            }
        }

        $newStaffId = $this->idGenerator->generateStaffId();
        $successorStaff = new StaffMemberRecord(
            id: $newStaffId,
            displayName: $sourceStaff->displayName,
            personnelNumber: $sourceStaff->personnelNumber,
            areaId: $command->targetAreaId,
            isMinor: $sourceStaff->isMinor,
            weeklyWorkDays: $sourceStaff->weeklyWorkDays,
            weeklyHours: $sourceStaff->weeklyHours,
            annualLeaveDays: $sourceStaff->annualLeaveDays,
            carryoverLeaveDays: $command->carryoverLeaveDays,
            overtimeCarryoverMinutes: $command->overtimeCarryoverMinutes,
            azvDays: $command->azvDays,
            regenerationDays: $command->regenerationDays,
            sortOrder: $nextTargetSortOrder,
            isActive: true,
            qualification: $sourceStaff->qualification,
            isKeyHolder: $sourceStaff->isKeyHolder,
            secondaryAreaIds: [],
            shortName: $sourceStaff->shortName,
            birthDate: $sourceStaff->birthDate,
            educationStatus: $sourceStaff->educationStatus,
            educationSpecialization: $sourceStaff->educationSpecialization,
            countsAsQualifiedSpecialist: $sourceStaff->countsAsQualifiedSpecialist,
            entryDate: $effectiveDateIso,
            exitDate: null,
            contractEndDate: $sourceStaff->contractEndDate,
            probationEndDate: $sourceStaff->probationEndDate,
            additionalLeaveDays: $sourceStaff->additionalLeaveDays,
            contractPhases: $sourceStaff->contractPhases,
            nonFacilityDayRule: $sourceStaff->nonFacilityDayRule,
            kitaRoles: $sourceStaff->kitaRoles,
            inactivePeriods: [],
            qualifications: $sourceStaff->qualifications,
            flextimeConfig: $sourceStaff->flextimeConfig,
            remoteWorkAllowed: $sourceStaff->remoteWorkAllowed,
            defaultDistributionMode: $sourceStaff->defaultDistributionMode,
            defaultFixedWeekdayHours: $sourceStaff->defaultFixedWeekdayHours,
            shiftTimeTemplates: $sourceStaff->shiftTimeTemplates,
            isScheduledInRoster: $sourceStaff->isScheduledInRoster,
        );

        $linkedUserSummary = $this->userTransferPort->findLinkedUserSummaryByStaff($sourceFacility->id, $sourceStaff->id);
        $now = $this->clock->now();
        $todayIso = $this->clock->today()->format('Y-m-d');
        $isImmediate = $effectiveDateIso <= $todayIso;

        $executeTransfer = function () use (
            $sourceFacility,
            $targetFacility,
            $carrierId,
            $effectiveYear,
            $effectiveDateIso,
            $previousDayIso,
            $sourceSnapshot,
            $targetSnapshot,
            $sourceStaff,
            $closedSourceStaff,
            $successorStaff,
            $linkedUserSummary,
            $isImmediate,
            $now,
            $command,
        ): TransferStaffMemberResult {
            $updatedSourceMembers = [];
            foreach ($sourceSnapshot->staffMembers as $member) {
                $updatedSourceMembers[] = $member->id->equals($sourceStaff->id)
                    ? $closedSourceStaff
                    : $member;
            }
            $this->workspaceRepository->save($sourceSnapshot->withStaffMembers($updatedSourceMembers));

            // Close any already-created subsequent planning years in source facility as well
            if ($this->workspaceCatalog !== null) {
                foreach ($this->workspaceCatalog->listAvailableYears($sourceFacility->id) as $year) {
                    if ($year <= $effectiveYear) {
                        continue;
                    }
                    $futureSnapshot = $this->workspaceRepository->load($sourceFacility->id, $year);
                    if ($futureSnapshot === null) {
                        continue;
                    }

                    $changed = false;
                    $futureMembers = [];
                    foreach ($futureSnapshot->staffMembers as $futureMember) {
                        if ($futureMember->id->equals($sourceStaff->id)) {
                            $futureMembers[] = $futureMember->withExitDate($previousDayIso);
                            $changed = true;
                        } else {
                            $futureMembers[] = $futureMember;
                        }
                    }

                    if ($changed) {
                        $this->workspaceRepository->save($futureSnapshot->withStaffMembers($futureMembers));
                    }
                }
            }

            $updatedTargetMembers = [...$targetSnapshot->staffMembers, $successorStaff];
            $this->workspaceRepository->save($targetSnapshot->withStaffMembers($updatedTargetMembers));

            $userRelinkedAt = null;
            $userRelinkedImmediately = false;
            $userRelinkDeferred = false;

            if ($linkedUserSummary !== null) {
                if ($isImmediate) {
                    $relinkedUserId = $this->userTransferPort->relinkUserToTransferredStaff(
                        sourceFacilityId: $sourceFacility->id,
                        sourceStaffId: $sourceStaff->id,
                        targetFacilityId: $targetFacility->id,
                        targetStaffId: $successorStaff->id,
                    );
                    if ($relinkedUserId !== null) {
                        $userRelinkedAt = $now;
                        $userRelinkedImmediately = true;
                    }
                } else {
                    $userRelinkDeferred = true;
                }
            }

            $transferRecord = new StaffTransferRecord(
                id: $this->idGenerator->generateUuidV7(),
                carrierId: $carrierId->toString(),
                sourceFacilityId: $sourceFacility->id->toString(),
                sourceStaffId: $sourceStaff->id->toString(),
                targetFacilityId: $targetFacility->id->toString(),
                targetStaffId: $successorStaff->id->toString(),
                effectiveDate: $effectiveDateIso,
                createdByUserId: $command->actor->getActorUserId()->toString(),
                createdAt: $now,
                linkedUserId: $linkedUserSummary?->userId,
                userRelinkedAt: $userRelinkedAt,
                note: $command->note,
            );

            $this->transferRepository->recordTransfer($transferRecord);

            $this->auditRecorder->recordAuditEvent(
                actor: $command->actor,
                action: 'staff.transferred',
                targetType: 'staff_transfer',
                targetId: $transferRecord->id,
                metadata: [
                    'carrier_id' => $carrierId->toString(),
                    'source_facility_id' => $sourceFacility->id->toString(),
                    'source_facility_name' => $sourceFacility->name,
                    'source_staff_id' => $sourceStaff->id->toString(),
                    'target_facility_id' => $targetFacility->id->toString(),
                    'target_facility_name' => $targetFacility->name,
                    'target_staff_id' => $successorStaff->id->toString(),
                    'target_area_id' => $command->targetAreaId?->toString(),
                    'effective_date' => $effectiveDateIso,
                    'source_exit_date' => $previousDayIso,
                    'linked_user_id' => $linkedUserSummary?->userId,
                    'user_relinked_immediately' => $userRelinkedImmediately,
                    'user_relink_deferred' => $userRelinkDeferred,
                    'carryover_leave_days' => $command->carryoverLeaveDays,
                    'overtime_carryover_minutes' => $command->overtimeCarryoverMinutes,
                    'azv_days' => $command->azvDays,
                    'regeneration_days' => $command->regenerationDays,
                ],
            );

            return new TransferStaffMemberResult(
                transfer: $transferRecord,
                successorStaff: $successorStaff,
                userRelinkedImmediately: $userRelinkedImmediately,
                userRelinkDeferred: $userRelinkDeferred,
            );
        };

        if ($this->entityManager !== null) {
            /** @var TransferStaffMemberResult $result */
            $result = $this->entityManager->wrapInTransaction($executeTransfer);

            return $result;
        }

        return $executeTransfer();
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
