<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\Dashboard;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Application\View\TimeRecordViewFormatter;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;

final readonly class LoadEmployeeClockDashboardHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private TimeRecordRevisionRepositoryInterface $revisionRepository,
        private ClockInterface $clock,
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private TimeRecordViewFormatter $formatter = new TimeRecordViewFormatter(),
    ) {
    }

    public function handle(LoadEmployeeClockDashboardQuery $query): EmployeeClockDashboardView
    {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canAccessDashboard($query->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Kein Zugriff auf die Stempeluhr dieser Einrichtung.');
        }

        $now = $this->clock->now();
        $today = $this->clock->today()->setTime(0, 0, 0);
        $todayIso = $today->format('Y-m-d');
        $todayLabel = $today->format('d.m.Y');

        $isEnabled = $facility->timeTrackingEnabled && $facility->storageMode === FacilityStorageMode::Database;
        $canClockOwn = $isEnabled && $this->accessPolicy->canClockOwn($query->actor, $facility);
        $canViewOverview = $this->accessPolicy->canViewAll($query->actor, $facility);

        $linkedStaffId = $query->actor->getLinkedStaffId();
        $linkedStaffDisplayName = $linkedStaffId !== null
            ? $this->resolveStaffName($query->facilityId, $linkedStaffId, (int) $today->format('Y'), $facility->planningYear)
            : null;

        if (!$isEnabled || $linkedStaffId === null) {
            return new EmployeeClockDashboardView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                storageMode: $facility->storageMode,
                timeTrackingEnabled: $isEnabled,
                overtimeCalculationSource: $facility->overtimeCalculationSource,
                canClockOwn: $canClockOwn,
                canViewOverview: $canViewOverview,
                hasLinkedStaff: $linkedStaffId !== null,
                linkedStaffId: $linkedStaffId?->toString(),
                linkedStaffDisplayName: $linkedStaffDisplayName,
                todayIso: $todayIso,
                todayLabel: $todayLabel,
                currentServerTimeIso: $now->format(\DateTimeInterface::ATOM),
                todayStatus: PunchSessionStatus::NotStarted,
                todayRecord: null,
                canCheckIn: false,
                canStartBreak: false,
                canEndBreak: false,
                canCheckOut: false,
                pendingConfirmations: [],
                recentRecords: [],
            );
        }

        $staffLabel = $linkedStaffDisplayName ?? $query->actor->getDisplayName();
        $fromDate = $today->modify('-13 days');

        $recentEntities = $this->timeRecordRepository->findByFacilityAndStaffInRange(
            $query->facilityId,
            $linkedStaffId,
            $fromDate,
            $today,
        );
        $pendingEntities = $this->timeRecordRepository->findPendingOrDisputedForStaff(
            $query->facilityId,
            $linkedStaffId,
        );

        $todayEntity = null;
        $allIds = [];
        foreach ($recentEntities as $entity) {
            $allIds[$entity->getId()] = $entity->getId();
            if ($entity->getWorkDateIso() === $todayIso) {
                $todayEntity = $entity;
            }
        }
        foreach ($pendingEntities as $entity) {
            $allIds[$entity->getId()] = $entity->getId();
        }

        $revisionsByRecordId = $this->revisionRepository->findByTimeRecordIds(array_values($allIds));

        $todayStatus = $todayEntity?->getStatus() ?? PunchSessionStatus::NotStarted;
        $todayView = $todayEntity !== null
            ? $this->formatter->formatRecord(
                record: $todayEntity,
                staffDisplayName: $staffLabel,
                areaId: null,
                areaName: null,
                canEdit: false,
                canRespond: $todayEntity->wasRetroactivelyEdited()
                    && (
                        $todayEntity->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation
                        || $todayEntity->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee
                    ),
                revisions: $revisionsByRecordId[$todayEntity->getId()] ?? [],
            )
            : null;

        $pendingViews = [];
        foreach ($pendingEntities as $entity) {
            $pendingViews[] = $this->formatter->formatRecord(
                record: $entity,
                staffDisplayName: $staffLabel,
                areaId: null,
                areaName: null,
                canEdit: false,
                canRespond: true,
                revisions: $revisionsByRecordId[$entity->getId()] ?? [],
            );
        }

        $recentViews = [];
        foreach ($recentEntities as $entity) {
            $recentViews[] = $this->formatter->formatRecord(
                record: $entity,
                staffDisplayName: $staffLabel,
                areaId: null,
                areaName: null,
                canEdit: false,
                canRespond: $entity->wasRetroactivelyEdited()
                    && (
                        $entity->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation
                        || $entity->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee
                    ),
                revisions: $revisionsByRecordId[$entity->getId()] ?? [],
            );
        }

        return new EmployeeClockDashboardView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            storageMode: $facility->storageMode,
            timeTrackingEnabled: $isEnabled,
            overtimeCalculationSource: $facility->overtimeCalculationSource,
            canClockOwn: $canClockOwn,
            canViewOverview: $canViewOverview,
            hasLinkedStaff: true,
            linkedStaffId: $linkedStaffId->toString(),
            linkedStaffDisplayName: $staffLabel,
            todayIso: $todayIso,
            todayLabel: $todayLabel,
            currentServerTimeIso: $now->format(\DateTimeInterface::ATOM),
            todayStatus: $todayStatus,
            todayRecord: $todayView,
            canCheckIn: $canClockOwn && ($todayStatus === PunchSessionStatus::NotStarted || $todayStatus === PunchSessionStatus::CheckedOut),
            canStartBreak: $canClockOwn && $todayStatus === PunchSessionStatus::Working,
            canEndBreak: $canClockOwn && $todayStatus === PunchSessionStatus::OnBreak,
            canCheckOut: $canClockOwn && $todayStatus === PunchSessionStatus::Working,
            pendingConfirmations: $pendingViews,
            recentRecords: $recentViews,
        );
    }

    private function resolveStaffName(
        FacilityId $facilityId,
        StaffId $staffId,
        int $currentYear,
        int $fallbackYear,
    ): ?string {
        $snapshot = $this->workspaceRepository->load($facilityId, $currentYear);
        if ($snapshot === null && $fallbackYear !== $currentYear) {
            $snapshot = $this->workspaceRepository->load($facilityId, $fallbackYear);
        }

        if ($snapshot === null) {
            return null;
        }

        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member->displayName;
            }
        }

        return null;
    }
}
