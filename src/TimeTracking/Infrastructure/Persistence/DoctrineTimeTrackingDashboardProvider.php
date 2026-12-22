<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\TimeTrackingDashboardProviderInterface;
use App\Contracts\TimeTracking\TimeTrackingDashboardSummary;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Domain\ManagementAlertEvaluator;
use App\TimeTracking\Domain\ManagementAlertRecordInput;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;

final readonly class DoctrineTimeTrackingDashboardProvider implements TimeTrackingDashboardProviderInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private DoctrineTimeRecordRepository $timeRecordRepository,
        private ManagementAlertEvaluator $alertEvaluator = new ManagementAlertEvaluator(),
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

        $employeeTodayStatus = null;
        $employeePendingConfirmations = 0;
        $employeeDisputedEdits = 0;
        $employeeOpenPastPunches = [];

        if ($forEmployeeStaffId !== null) {
            $todayRecord = $this->timeRecordRepository->findByFacilityStaffAndDate($facilityId, $forEmployeeStaffId, $today);
            $employeeTodayStatus = $this->mapPunchStatus($todayRecord?->getStatus());

            foreach ($this->timeRecordRepository->findPendingOrDisputedForStaff($facilityId, $forEmployeeStaffId) as $record) {
                if ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation) {
                    ++$employeePendingConfirmations;
                } elseif ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee) {
                    ++$employeeDisputedEdits;
                }
            }

            foreach ($this->timeRecordRepository->findOpenBeforeDateForStaff($facilityId, $forEmployeeStaffId, $today) as $openRecord) {
                $openSummary = DoctrineTrackedWorkTimeProvider::toOpenPastSummary($openRecord);
                if ($openSummary !== null) {
                    $employeeOpenPastPunches[] = $openSummary;
                }
            }
        }

        $activeManagementAlertsCount = 0;
        $pendingEmployeeConfirmationsTotal = 0;
        $disputedEditsTotal = 0;
        $openPastPunchesTotal = 0;

        if ($includeManagementMetrics) {
            $openPastPunchesTotal = count($this->timeRecordRepository->findOpenBeforeDateByFacility($facilityId, $today));
            foreach ($this->timeRecordRepository->findPendingOrDisputedByFacility($facilityId) as $record) {
                if ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation) {
                    ++$pendingEmployeeConfirmationsTotal;
                } elseif ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee) {
                    ++$disputedEditsTotal;
                }
            }

            $referenceDate = $today->setTime(0, 0, 0);
            $alertWindowStart = $referenceDate->modify(sprintf('-%d days', max(1, $facility->alertWindowDays)));
            $alertRecords = $this->timeRecordRepository->findByFacilityInRange($facilityId, $alertWindowStart, $referenceDate);

            if ($alertRecords !== []) {
                $alertInputs = [];
                foreach ($alertRecords as $alertRecord) {
                    $staffIdStr = $alertRecord->getStaffIdString();
                    $alertInputs[] = new ManagementAlertRecordInput(
                        staffId: $staffIdStr,
                        staffDisplayName: $staffIdStr,
                        areaName: null,
                        workDateIso: $alertRecord->getWorkDateIso(),
                        statutoryBreakWarningTriggered: $alertRecord->isStatutoryBreakWarningTriggered(),
                        spontaneousOvertimeMinutes: $alertRecord->getSpontaneousOvertimeMinutes(),
                        spontaneousOvertimeReason: $alertRecord->getSpontaneousOvertimeReason(),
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
