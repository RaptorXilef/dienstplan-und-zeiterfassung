<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\TimeTrackingDashboardProviderInterface;
use App\Contracts\TimeTracking\TimeTrackingDashboardSummary;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Domain\ManagementAlertEvaluator;
use App\TimeTracking\Domain\ManagementAlertRecordInput;
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\RestPeriodEvaluator;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;

final readonly class DoctrineTimeTrackingDashboardProvider implements TimeTrackingDashboardProviderInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private DoctrineTimeRecordRepository $timeRecordRepository,
        private ?ClockInterface $clock = null,
        private ?PlanningWorkspaceRepositoryInterface $workspaceRepository = null,
        private ManagementAlertEvaluator $alertEvaluator = new ManagementAlertEvaluator(),
        private OvernightShiftPolicy $overnightPolicy = new OvernightShiftPolicy(),
        private RestPeriodEvaluator $restPeriodEvaluator = new RestPeriodEvaluator(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
    ) {
    }

    public function summarizeForFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $today,
        ?StaffId $forEmployeeStaffId,
        bool $includeManagementMetrics,
    ): TimeTrackingDashboardSummary {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || !$facility->timeTrackingEnabled) {
            return TimeTrackingDashboardSummary::empty();
        }

        $now = $this->clock?->now() ?? $today;
        $employeeTodayStatus = null;
        $employeePendingConfirmations = 0;
        $employeeDisputedEdits = 0;
        $employeeOpenPastPunches = [];

        if ($forEmployeeStaffId !== null) {
            $openPastForStaff = $this->timeRecordRepository->findOpenBeforeDateForStaff($facilityId, $forEmployeeStaffId, $today);
            $activeOvernightRecord = null;
            foreach ($openPastForStaff as $openRecord) {
                if ($this->overnightPolicy->isActiveOvernightFromIntervals(
                    status: $openRecord->getStatus(),
                    workDate: $openRecord->getWorkDate(),
                    physicalSegments: $openRecord->getPhysicalSegments(),
                    billedSegments: $openRecord->getSegments(),
                    now: $now,
                )) {
                    $activeOvernightRecord = $openRecord;
                    continue;
                }

                $openSummary = DoctrineTrackedWorkTimeProvider::toOpenPastSummary($openRecord);
                if ($openSummary !== null) {
                    $employeeOpenPastPunches[] = $openSummary;
                }
            }

            $todayRecord = $activeOvernightRecord
                ?? $this->timeRecordRepository->findByFacilityStaffAndDate($facilityId, $forEmployeeStaffId, $today);
            $employeeTodayStatus = $this->mapPunchStatus($todayRecord?->getStatus());

            foreach ($this->timeRecordRepository->findPendingOrDisputedForStaff($facilityId, $forEmployeeStaffId) as $record) {
                if ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation) {
                    ++$employeePendingConfirmations;
                } elseif ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee) {
                    ++$employeeDisputedEdits;
                }
            }
        }

        $activeManagementAlertsCount = 0;
        $pendingEmployeeConfirmationsTotal = 0;
        $disputedEditsTotal = 0;
        $openPastPunchesTotal = 0;

        if ($includeManagementMetrics) {
            foreach ($this->timeRecordRepository->findOpenBeforeDateByFacility($facilityId, $today) as $openRecord) {
                if ($this->overnightPolicy->isActiveOvernightFromIntervals(
                    status: $openRecord->getStatus(),
                    workDate: $openRecord->getWorkDate(),
                    physicalSegments: $openRecord->getPhysicalSegments(),
                    billedSegments: $openRecord->getSegments(),
                    now: $now,
                )) {
                    continue;
                }
                ++$openPastPunchesTotal;
            }
            foreach ($this->timeRecordRepository->findPendingOrDisputedByFacility($facilityId) as $record) {
                if ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation) {
                    ++$pendingEmployeeConfirmationsTotal;
                } elseif ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee) {
                    ++$disputedEditsTotal;
                }
            }

            $referenceDate = $today->setTime(0, 0, 0);
            $alertWindowStart = $referenceDate->modify(sprintf('-%d days', max(1, $facility->alertWindowDays) + 2));
            $alertRecords = $this->timeRecordRepository->findByFacilityInRange($facilityId, $alertWindowStart, $referenceDate);

            if ($alertRecords !== []) {
                /** @var array<string, StaffMemberRecord> $staffById */
                $staffById = [];
                if ($this->workspaceRepository !== null) {
                    $snapshot = $this->workspaceRepository->load($facilityId, (int) $referenceDate->format('Y'))
                        ?? $this->workspaceRepository->load($facilityId, $facility->planningYear);
                    if ($snapshot !== null) {
                        foreach ($snapshot->staffMembers as $member) {
                            $staffById[$member->id->toString()] = $member;
                        }
                    }
                }

                $alertInputs = [];
                foreach ($alertRecords as $alertRecord) {
                    $staffIdStr = $alertRecord->getStaffIdString();
                    $staffMember = $staffById[$staffIdStr] ?? null;
                    $isMinor = $staffMember !== null
                        && $this->employmentResolver->isMinorOnDate($staffMember, $alertRecord->getWorkDate());
                    $physicalSegments = $alertRecord->getPhysicalSegments();
                    $billedSegments = $alertRecord->getSegments();

                    $alertInputs[] = new ManagementAlertRecordInput(
                        staffId: $staffIdStr,
                        staffDisplayName: $staffMember !== null ? $staffMember->displayName : $staffIdStr,
                        areaName: null,
                        workDateIso: $alertRecord->getWorkDateIso(),
                        statutoryBreakWarningTriggered: $alertRecord->isStatutoryBreakWarningTriggered(),
                        spontaneousOvertimeMinutes: $alertRecord->getSpontaneousOvertimeMinutes(),
                        spontaneousOvertimeReason: $alertRecord->getSpontaneousOvertimeReason(),
                        earlyStartMinutes: $alertRecord->getEarlyStartMinutes(),
                        earlyStartReason: $alertRecord->getEarlyStartReason(),
                        firstStartAt: $this->restPeriodEvaluator->earliestStartAt($physicalSegments, $billedSegments),
                        lastEndAt: $this->restPeriodEvaluator->latestClosedEndAt($physicalSegments, $billedSegments),
                        isMinor: $isMinor,
                    );
                }

                $alerts = $this->alertEvaluator->evaluate(
                    records: $alertInputs,
                    referenceDate: $referenceDate,
                    alertWindowDays: $facility->alertWindowDays,
                    breakWarningAlertThresholdCount: $facility->breakWarningAlertThresholdCount,
                    spontaneousOvertimeAlertThresholdMinutes: $facility->spontaneousOvertimeAlertThresholdMinutes,
                );
                $activeManagementAlertsCount = count($alerts);
            }
        }

        return new TimeTrackingDashboardSummary(
            employeeTodayStatus: $employeeTodayStatus,
            employeePendingEditConfirmationsCount: $employeePendingConfirmations,
            employeeDisputedEditsCount: $employeeDisputedEdits,
            activeManagementAlertsCount: $activeManagementAlertsCount,
            pendingEmployeeConfirmationsTotal: $pendingEmployeeConfirmationsTotal,
            disputedEditsTotal: $disputedEditsTotal,
            employeeOpenPastPunches: $employeeOpenPastPunches,
            openPastPunchesTotal: $openPastPunchesTotal,
        );
    }

    private function mapPunchStatus(?PunchSessionStatus $status): DashboardPunchStatus
    {
        return match ($status) {
            PunchSessionStatus::Working => DashboardPunchStatus::Working,
            PunchSessionStatus::OnBreak => DashboardPunchStatus::OnBreak,
            PunchSessionStatus::CheckedOut => DashboardPunchStatus::CheckedOut,
            default => DashboardPunchStatus::NotStarted,
        };
    }
}
