<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\UpdateStaffMember;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\StaffManagement\Application\StaffMemberNotFoundException;
use App\StaffManagement\Application\Support\CrossYearStaffSynchronizer;

final readonly class UpdateStaffMemberHandler
{
    private const string OPEN_ENDED_DEACTIVATION_TO_DATE = '9999-12-31';

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ?ClockInterface $clock = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
    ) {
    }

    public function handle(UpdateStaffMemberCommand $command): StaffMemberRecord
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        if ($command->areaId !== null) {
            $this->assertAreaBelongsToFacility($facility->id, $command->areaId);
        }

        foreach ($command->secondaryAreaIds as $secondaryAreaId) {
            $this->assertAreaBelongsToFacility($facility->id, $secondaryAreaId);
            if ($command->areaId !== null && $command->areaId->equals($secondaryAreaId)) {
                throw new \InvalidArgumentException('Ein zusaetzlicher Einsatzbereich darf nicht mit dem Hauptbereich identisch sein.');
            }
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $legacyQualification = $command->educationStatus?->toLegacyQualification() ?? $command->qualification;
        $today = ($this->clock?->today() ?? new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->setTime(0, 0, 0);
        $todayIso = $today->format('Y-m-d');

        $previousRecord = null;
        $updatedRecord = null;
        $updatedStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($command->staffId)) {
                $previousRecord = $member;
                $mergedInactivePeriods = $this->resolveUpdatedInactivePeriods($member, $command, $today, $todayIso);
                $updatedRecord = new StaffMemberRecord(
                    id: $member->id,
                    displayName: $command->displayName,
                    personnelNumber: $command->personnelNumber,
                    areaId: $command->areaId,
                    isMinor: $command->isMinor,
                    weeklyWorkDays: $command->weeklyWorkDays,
                    weeklyHours: $command->weeklyHours,
                    annualLeaveDays: $command->annualLeaveDays,
                    carryoverLeaveDays: $command->carryoverLeaveDays,
                    overtimeCarryoverMinutes: $command->overtimeCarryoverMinutes,
                    azvDays: $command->azvDays,
                    regenerationDays: $command->regenerationDays,
                    sortOrder: $member->sortOrder,
                    isActive: $command->isActive,
                    qualification: $legacyQualification,
                    isKeyHolder: $command->isKeyHolder,
                    secondaryAreaIds: $command->secondaryAreaIds,
                    shortName: $command->shortName,
                    birthDate: $command->preserveConfidentialFields ? $member->birthDate : $command->birthDate,
                    educationStatus: $command->educationStatus,
                    educationSpecialization: $command->educationSpecialization,
                    countsAsQualifiedSpecialist: $command->countsAsQualifiedSpecialist,
                    entryDate: $command->entryDate,
                    exitDate: $command->exitDate,
                    contractEndDate: $command->preserveConfidentialFields ? $member->contractEndDate : $command->contractEndDate,
                    probationEndDate: $command->preserveConfidentialFields ? $member->probationEndDate : $command->probationEndDate,
                    additionalLeaveDays: $command->preserveConfidentialFields ? $member->additionalLeaveDays : $command->additionalLeaveDays,
                    contractPhases: $command->contractPhases,
                    nonFacilityDayRule: $command->nonFacilityDayRule,
                    kitaRoles: $command->kitaRoles,
                    inactivePeriods: $mergedInactivePeriods,
                    qualifications: $command->qualifications,
                    flextimeConfig: $command->flextimeConfig,
                    remoteWorkAllowed: $command->remoteWorkAllowed,
                    defaultDistributionMode: $command->defaultDistributionMode,
                    defaultFixedWeekdayHours: $command->defaultFixedWeekdayHours,
                    shiftTimeTemplates: $member->shiftTimeTemplates,
                    isScheduledInRoster: $command->isScheduledInRoster,
                    defaultFlexibleDailyHourPool: $command->defaultFlexibleDailyHourPool,
                );
                $updatedStaff[] = $updatedRecord;
            } else {
                $updatedStaff[] = $member;
            }
        }

        if ($updatedRecord === null) {
            throw StaffMemberNotFoundException::withId($command->staffId);
        }

        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveStaffMembers($facility->id, $facility->planningYear, $updatedStaff);
        } else {
            $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaff));
        }

        (new CrossYearStaffSynchronizer(
            $this->workspaceCatalog,
            $this->workspaceRepository,
            $scopedWriter,
        ))->syncAfterUpdate($facility, $previousRecord, $updatedRecord);

        if ($this->affectsSignedTimesheets($previousRecord, $updatedRecord)) {
            $this->signatureChangeNotifier?->notifyStaffSignedMonthsChanged(
                facilityId: $facility->id,
                staffId: $command->staffId,
                source: 'staff_management.staff_updated',
            );
        }

        return $updatedRecord;
    }

    /**
     * Preserves system-managed deactivation periods across staff form edits and keeps
     * them in sync if isActive is toggled directly inside the edit form.
     *
     * @return list<InactivePeriodRecord>
     */
    private function resolveUpdatedInactivePeriods(
        StaffMemberRecord $existing,
        UpdateStaffMemberCommand $command,
        \DateTimeImmutable $today,
        string $todayIso,
    ): array {
        $deactivationPeriods = [];
        foreach ($existing->inactivePeriods as $period) {
            if ($period->type === InactivePeriodType::Deaktiviert) {
                $deactivationPeriods[] = $period;
            }
        }

        if ($existing->isActive && !$command->isActive) {
            $hasOpenEnded = false;
            foreach ($deactivationPeriods as $period) {
                if ($period->toDate === self::OPEN_ENDED_DEACTIVATION_TO_DATE) {
                    $hasOpenEnded = true;
                    break;
                }
            }
            if (!$hasOpenEnded) {
                $effectiveFromIso = ($command->entryDate !== null && $command->entryDate > $todayIso)
                    ? $command->entryDate
                    : $todayIso;
                $deactivationPeriods[] = new InactivePeriodRecord(
                    type: InactivePeriodType::Deaktiviert,
                    fromDate: $effectiveFromIso,
                    toDate: self::OPEN_ENDED_DEACTIVATION_TO_DATE,
                    note: 'Inaktiv',
                );
            }
        } elseif (!$existing->isActive && $command->isActive) {
            $yesterdayIso = $today->modify('-1 day')->format('Y-m-d');
            $closedDeactivations = [];
            foreach ($deactivationPeriods as $period) {
                if ($period->toDate === self::OPEN_ENDED_DEACTIVATION_TO_DATE) {
                    if ($todayIso > $period->fromDate) {
                        $closedDeactivations[] = new InactivePeriodRecord(
                            type: InactivePeriodType::Deaktiviert,
                            fromDate: $period->fromDate,
                            toDate: $yesterdayIso,
                            note: $period->note,
                        );
                    }
                    continue;
                }
                $closedDeactivations[] = $period;
            }
            $deactivationPeriods = $closedDeactivations;
        }

        $manualPeriods = [];
        $sourceManual = $command->preserveConfidentialFields ? $existing->inactivePeriods : $command->inactivePeriods;
        foreach ($sourceManual as $period) {
            if ($period->type === InactivePeriodType::Deaktiviert) {
                continue;
            }
            $manualPeriods[] = $period;
        }

        return [...$manualPeriods, ...$deactivationPeriods];
    }

    private function affectsSignedTimesheets(StaffMemberRecord $before, StaffMemberRecord $after): bool
    {
        return $before->displayName !== $after->displayName
            || $before->personnelNumber !== $after->personnelNumber
            || $before->areaId?->toString() !== $after->areaId?->toString()
            || $before->isMinor !== $after->isMinor
            || $before->birthDate !== $after->birthDate
            || $before->weeklyWorkDays !== $after->weeklyWorkDays
            || abs($before->weeklyHours - $after->weeklyHours) > 0.0001
            || $before->overtimeCarryoverMinutes !== $after->overtimeCarryoverMinutes
            || $before->entryDate !== $after->entryDate
            || $before->exitDate !== $after->exitDate
            || $before->isActive !== $after->isActive
            || $before->isScheduledInRoster !== $after->isScheduledInRoster
            || $before->defaultDistributionMode !== $after->defaultDistributionMode
            || $before->defaultFixedWeekdayHours !== $after->defaultFixedWeekdayHours
            || $before->defaultFlexibleDailyHourPool !== $after->defaultFlexibleDailyHourPool
            || $before->contractPhases != $after->contractPhases
            || $before->inactivePeriods != $after->inactivePeriods
            || $before->nonFacilityDayRule != $after->nonFacilityDayRule
            || $before->flextimeConfig != $after->flextimeConfig;
    }

    private function assertAreaBelongsToFacility(FacilityId $facilityId, AreaId $areaId): void
    {
        foreach ($this->facilityDirectory->findAreasByFacilityId($facilityId) as $area) {
            if ($area->id->equals($areaId)) {
                return;
            }
        }

        throw new \InvalidArgumentException(sprintf('Der gewaehlte Bereich "%s" gehoert nicht zu dieser Einrichtung.', $areaId->toString()));
    }
}
