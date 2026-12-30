<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\StaffUserTransferPortInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\StaffTransferRecord;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\Contracts\Workspace\StaffTransferRequestCleanupInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\StaffManagement\Application\StaffMemberNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class TransferStaffMemberHandler
{
    /**
     * @param iterable<StaffTransferRequestCleanupInterface> $requestCleanups
     */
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
        #[AutowireIterator('app.staff_transfer_request_cleanup')]
        private iterable $requestCleanups = [],
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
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

        $utc = new \DateTimeZone('UTC');
        $effectiveDate = new \DateTimeImmutable($effectiveDateIso.' 00:00:00', $utc);
        $previousDayIso = $effectiveDate->modify('-1 day')->format('Y-m-d');
        $samePeriodEndYear = $targetFacility->annualSummaryCutoffDate
            ->resolvePeriodForDate($effectiveDate)
            ->endYear;

        $closedSourceStaff = $sourceStaff->withExitDate($previousDayIso);

        $nextTargetSortOrder = 0;
        foreach ($targetSnapshot->staffMembers as $existingTargetMember) {
            if ($existingTargetMember->sortOrder >= $nextTargetSortOrder) {
                $nextTargetSortOrder = $existingTargetMember->sortOrder + 1;
            }
        }

        $effectiveAnnualLeave = $command->annualLeaveDays ?? 0.0;
        $effectiveAdditionalLeave = $command->additionalLeaveDays ?? 0.0;

        $newStaffId = $this->idGenerator->generateStaffId();
        $successorStaff = new StaffMemberRecord(
            id: $newStaffId,
            displayName: $sourceStaff->displayName,
            personnelNumber: $sourceStaff->personnelNumber,
            areaId: $command->targetAreaId,
            isMinor: $sourceStaff->isMinor,
            weeklyWorkDays: $sourceStaff->weeklyWorkDays,
            weeklyHours: $sourceStaff->weeklyHours,
            annualLeaveDays: $effectiveAnnualLeave,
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
            additionalLeaveDays: $effectiveAdditionalLeave,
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
            defaultFlexibleDailyHourPool: $sourceStaff->defaultFlexibleDailyHourPool,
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
            $samePeriodEndYear,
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
            if ($this->entityManager !== null) {
                $connection = $this->entityManager->getConnection();
                if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
                    $connection->fetchOne(
                        'SELECT id FROM staff_members WHERE facility_id = :fid AND staff_id = :sid FOR UPDATE',
                        [
                            'fid' => $sourceFacility->id->toString(),
                            'sid' => $sourceStaff->id->toString(),
                        ],
                    );
                }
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

            $scopedWriter = $this->scopedWorkspaceWriter
                ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);

            $updatedSourceMembers = [];
            foreach ($sourceSnapshot->staffMembers as $member) {
                $updatedSourceMembers[] = $member->id->equals($sourceStaff->id)
                    ? $closedSourceStaff
                    : $member;
            }
            if ($scopedWriter !== null) {
                $scopedWriter->saveStaffMembers($sourceFacility->id, $effectiveYear, $updatedSourceMembers);
            } else {
                $this->workspaceRepository->save($sourceSnapshot->withStaffMembers($updatedSourceMembers));
            }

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
                        if ($scopedWriter !== null) {
                            $scopedWriter->saveStaffMembers($sourceFacility->id, $year, $futureMembers);
                        } else {
                            $this->workspaceRepository->save($futureSnapshot->withStaffMembers($futureMembers));
                        }
                    }
                }
            }

            $updatedTargetMembers = [...$targetSnapshot->staffMembers, $successorStaff];
            if ($scopedWriter !== null) {
                $scopedWriter->saveStaffMembers($targetFacility->id, $effectiveYear, $updatedTargetMembers);
            } else {
                $this->workspaceRepository->save($targetSnapshot->withStaffMembers($updatedTargetMembers));
            }

            // Propagate successor staff into any already-created future target-year snapshots
            // (preserving opening balances within the same Kita-Jahr period and granting fresh
            // full annual entitlement for subsequent annual periods).
            if ($this->workspaceCatalog !== null) {
                foreach ($this->workspaceCatalog->listAvailableYears($targetFacility->id) as $year) {
                    if ($year <= $effectiveYear) {
                        continue;
                    }
                    $futureTargetSnapshot = $this->workspaceRepository->load($targetFacility->id, $year);
                    if ($futureTargetSnapshot === null) {
                        continue;
                    }

                    $alreadyPresent = false;
                    $futureNextSortOrder = 0;
                    foreach ($futureTargetSnapshot->staffMembers as $existingFutureMember) {
                        if ($existingFutureMember->id->equals($successorStaff->id)) {
                            $alreadyPresent = true;
                            break;
                        }
                        if ($existingFutureMember->sortOrder >= $futureNextSortOrder) {
                            $futureNextSortOrder = $existingFutureMember->sortOrder + 1;
                        }
                    }

                    if ($alreadyPresent) {
                        continue;
                    }

                    $futureSuccessor = $year <= $samePeriodEndYear
                        ? $successorStaff->withSortOrder($futureNextSortOrder)
                        : new StaffMemberRecord(
                            id: $successorStaff->id,
                            displayName: $successorStaff->displayName,
                            personnelNumber: $successorStaff->personnelNumber,
                            areaId: $successorStaff->areaId,
                            isMinor: $successorStaff->isMinor,
                            weeklyWorkDays: $successorStaff->weeklyWorkDays,
                            weeklyHours: $successorStaff->weeklyHours,
                            annualLeaveDays: $sourceStaff->annualLeaveDays,
                            carryoverLeaveDays: 0.0,
                            overtimeCarryoverMinutes: 0,
                            azvDays: $sourceStaff->azvDays,
                            regenerationDays: $sourceStaff->regenerationDays,
                            sortOrder: $futureNextSortOrder,
                            isActive: true,
                            qualification: $successorStaff->qualification,
                            isKeyHolder: $successorStaff->isKeyHolder,
                            secondaryAreaIds: [],
                            shortName: $successorStaff->shortName,
                            birthDate: $successorStaff->birthDate,
                            educationStatus: $successorStaff->educationStatus,
                            educationSpecialization: $successorStaff->educationSpecialization,
                            countsAsQualifiedSpecialist: $successorStaff->countsAsQualifiedSpecialist,
                            entryDate: $successorStaff->entryDate,
                            exitDate: null,
                            contractEndDate: $successorStaff->contractEndDate,
                            probationEndDate: $successorStaff->probationEndDate,
                            additionalLeaveDays: $sourceStaff->additionalLeaveDays,
                            contractPhases: $successorStaff->contractPhases,
                            nonFacilityDayRule: $successorStaff->nonFacilityDayRule,
                            kitaRoles: $successorStaff->kitaRoles,
                            inactivePeriods: [],
                            qualifications: $successorStaff->qualifications,
                            flextimeConfig: $successorStaff->flextimeConfig,
                            remoteWorkAllowed: $successorStaff->remoteWorkAllowed,
                            defaultDistributionMode: $successorStaff->defaultDistributionMode,
                            defaultFixedWeekdayHours: $successorStaff->defaultFixedWeekdayHours,
                            shiftTimeTemplates: $successorStaff->shiftTimeTemplates,
                            isScheduledInRoster: $successorStaff->isScheduledInRoster,
                            defaultFlexibleDailyHourPool: $successorStaff->defaultFlexibleDailyHourPool,
                        );

                    if ($scopedWriter !== null) {
                        $scopedWriter->saveStaffMembers($targetFacility->id, $year, [...$futureTargetSnapshot->staffMembers, $futureSuccessor]);
                    } else {
                        $this->workspaceRepository->save(
                            $futureTargetSnapshot->withStaffMembers([...$futureTargetSnapshot->staffMembers, $futureSuccessor]),
                        );
                    }
                }
            }

            $cancelledSourceRequestsCount = 0;
            foreach ($this->requestCleanups as $cleanup) {
                $cancelledSourceRequestsCount += $cleanup->handleSourceFacilityTransfer(
                    sourceFacilityId: $sourceFacility->id,
                    sourceStaffId: $sourceStaff->id,
                    effectiveDateIso: $effectiveDateIso,
                    actor: $command->actor,
                );
            }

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

            try {
                $this->transferRepository->recordTransfer($transferRecord);
            } catch (UniqueConstraintViolationException $exception) {
                throw new \InvalidArgumentException('Fuer diesen Mitarbeiter wurde bereits eine dauerhafte Versetzung durchgefuehrt.', previous: $exception);
            }

            $this->signatureChangeNotifier?->notifyStaffSignedMonthsChanged(
                facilityId: $sourceFacility->id,
                staffId: $sourceStaff->id,
                source: 'staff_management.staff_transferred',
                actor: $command->actor,
                metadata: [
                    'effective_date' => $effectiveDateIso,
                    'source_exit_date' => $previousDayIso,
                ],
            );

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
                    'annual_leave_days' => $successorStaff->annualLeaveDays,
                    'additional_leave_days' => $successorStaff->additionalLeaveDays,
                    'overtime_carryover_minutes' => $command->overtimeCarryoverMinutes,
                    'azv_days' => $command->azvDays,
                    'regeneration_days' => $command->regenerationDays,
                    'cancelled_source_requests_count' => $cancelledSourceRequestsCount,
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
            $connection = $this->entityManager->getConnection();
            $connection->beginTransaction();

            try {
                $result = $executeTransfer();
                $connection->commit();

                return $result;
            } catch (\Throwable $exception) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }

                throw $exception;
            }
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
