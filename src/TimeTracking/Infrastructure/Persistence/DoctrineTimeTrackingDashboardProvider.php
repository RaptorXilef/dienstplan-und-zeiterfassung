<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\TimeTracking\DashboardPunchStatus;
use App\Contracts\TimeTracking\LiveStaffPresenceEntry;
use App\Contracts\TimeTracking\TimeTrackingDashboardProviderInterface;
use App\Contracts\TimeTracking\TimeTrackingDashboardSummary;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Application\Port\TimeTrackingAlertAcknowledgmentRepositoryInterface;
use App\TimeTracking\Domain\ManagementAlertEvaluator;
use App\TimeTracking\Domain\ManagementAlertRecordInput;
use App\TimeTracking\Domain\ManagementTimeTrackingAlert;
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\RestPeriodEvaluator;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;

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
        private ?TimeTrackingAlertAcknowledgmentRepositoryInterface $alertAcknowledgmentRepository = null,
    ) {
    }

    public function summarizeForFacility(
        FacilityId $facilityId,
        \DateTimeImmutable $today,
        ?StaffId $forEmployeeStaffId,
        bool $includeManagementMetrics,
        ?WorkspaceSnapshot $workspaceSnapshot = null,
    ): TimeTrackingDashboardSummary {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || !$facility->timeTrackingEnabled) {
            return TimeTrackingDashboardSummary::empty();
        }

        $now = $this->clock?->now() ?? $today;
        $referenceDate = $today->setTime(0, 0, 0);
        $todayIso = $referenceDate->format('Y-m-d');
        $forEmployeeStaffIdStr = $forEmployeeStaffId?->toString();

        $employeeTodayStatus = null;
        $employeePendingConfirmations = 0;
        $employeeDisputedEdits = 0;
        $employeeOpenPastPunches = [];

        $activeManagementAlertsCount = 0;
        $pendingEmployeeConfirmationsTotal = 0;
        $disputedEditsTotal = 0;
        $openPastPunchesTotal = 0;
        /** @var array<string, LiveStaffPresenceEntry> $presenceByStaffId */
        $presenceByStaffId = [];

        if ($includeManagementMetrics) {
            $displayTimezone = new \DateTimeZone('Europe/Berlin');
            $employeeActiveOvernightRecord = null;

            foreach ($this->timeRecordRepository->findOpenBeforeDateByFacility($facilityId, $today) as $openRecord) {
                $isActiveOvernight = $this->overnightPolicy->isActiveOvernightFromIntervals(
                    status: $openRecord->getStatus(),
                    workDate: $openRecord->getWorkDate(),
                    physicalSegments: $openRecord->getPhysicalSegments(),
                    billedSegments: $openRecord->getSegments(),
                    now: $now,
                );
                $isOwnStaff = $forEmployeeStaffIdStr !== null && $openRecord->getStaffIdString() === $forEmployeeStaffIdStr;

                if ($isActiveOvernight) {
                    $overnightEntry = $this->buildLivePresenceEntry($openRecord, $displayTimezone);
                    if ($overnightEntry !== null) {
                        $presenceByStaffId[$overnightEntry->staffId] = $overnightEntry;
                    }
                    if ($isOwnStaff) {
                        $employeeActiveOvernightRecord = $openRecord;
                    }
                    continue;
                }

                ++$openPastPunchesTotal;
                if ($isOwnStaff) {
                    $openSummary = DoctrineTrackedWorkTimeProvider::toOpenPastSummary($openRecord);
                    if ($openSummary !== null) {
                        $employeeOpenPastPunches[] = $openSummary;
                    }
                }
            }

            foreach ($this->timeRecordRepository->findPendingOrDisputedByFacility($facilityId) as $record) {
                $isOwnStaff = $forEmployeeStaffIdStr !== null && $record->getStaffIdString() === $forEmployeeStaffIdStr;
                if ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::PendingEmployeeConfirmation) {
                    ++$pendingEmployeeConfirmationsTotal;
                    if ($isOwnStaff) {
                        ++$employeePendingConfirmations;
                    }
                } elseif ($record->getConfirmationStatus() === TimeEntryConfirmationStatus::DisputedByEmployee) {
                    ++$disputedEditsTotal;
                    if ($isOwnStaff) {
                        ++$employeeDisputedEdits;
                    }
                }
            }

            $alertWindowStart = $referenceDate->modify(sprintf('-%d days', max(1, $facility->alertWindowDays) + 2));
            $alertRecords = $this->timeRecordRepository->findByFacilityInRange($facilityId, $alertWindowStart, $referenceDate);

            $employeeTodayRecord = $employeeActiveOvernightRecord;

            if ($alertRecords !== []) {
                /** @var array<string, StaffMemberRecord> $staffById */
                $staffById = [];
                $snapshot = $workspaceSnapshot;
                if ($snapshot === null && $this->workspaceRepository !== null) {
                    $snapshot = $this->workspaceRepository->load($facilityId, (int) $referenceDate->format('Y'))
                        ?? $this->workspaceRepository->load($facilityId, $facility->planningYear);
                }
                if ($snapshot !== null) {
                    foreach ($snapshot->staffMembers as $member) {
                        $staffById[$member->id->toString()] = $member;
                    }
                }

                $alertInputs = [];
                foreach ($alertRecords as $alertRecord) {
                    $staffIdStr = $alertRecord->getStaffIdString();
                    if ($alertRecord->getWorkDateIso() === $todayIso) {
                        if ($employeeTodayRecord === null && $forEmployeeStaffIdStr !== null && $staffIdStr === $forEmployeeStaffIdStr) {
                            $employeeTodayRecord = $alertRecord;
                        }
                        $todayEntry = $this->buildLivePresenceEntry($alertRecord, $displayTimezone);
                        if ($todayEntry !== null) {
                            $existing = $presenceByStaffId[$staffIdStr] ?? null;
                            if (
                                $existing === null
                                || $todayEntry->status === DashboardPunchStatus::Working
                                || $todayEntry->status === DashboardPunchStatus::OnBreak
                            ) {
                                $presenceByStaffId[$staffIdStr] = $todayEntry;
                            }
                        }
                    }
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
                if ($alerts !== [] && $this->alertAcknowledgmentRepository !== null) {
                    $ackMap = $this->alertAcknowledgmentRepository->findAcknowledgedByFacility($facilityId);
                    $alerts = array_filter(
                        $alerts,
                        static fn (ManagementTimeTrackingAlert $alert): bool => !isset($ackMap[$alert->alertKey]),
                    );
                }
                $activeManagementAlertsCount = count($alerts);
            }

            if ($forEmployeeStaffId !== null) {
                $employeeTodayStatus = $this->mapPunchStatus($employeeTodayRecord?->getStatus());
            }
        } elseif ($forEmployeeStaffId !== null) {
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

        return new TimeTrackingDashboardSummary(
            employeeTodayStatus: $employeeTodayStatus,
            employeePendingEditConfirmationsCount: $employeePendingConfirmations,
            employeeDisputedEditsCount: $employeeDisputedEdits,
            activeManagementAlertsCount: $activeManagementAlertsCount,
            pendingEmployeeConfirmationsTotal: $pendingEmployeeConfirmationsTotal,
            disputedEditsTotal: $disputedEditsTotal,
            employeeOpenPastPunches: $employeeOpenPastPunches,
            openPastPunchesTotal: $openPastPunchesTotal,
            todayStaffPresences: array_values($presenceByStaffId),
        );
    }

    private function buildLivePresenceEntry(
        TimeRecordEntity $record,
        \DateTimeZone $displayTimezone,
    ): ?LiveStaffPresenceEntry {
        $mappedStatus = $this->mapPunchStatus($record->getStatus());
        if ($mappedStatus === DashboardPunchStatus::NotStarted) {
            return null;
        }

        $sinceFormatted = null;
        $isRemote = false;

        $segments = $record->getPhysicalSegments();
        if ($segments === []) {
            $segments = $record->getSegments();
        }
        $openSegment = null;
        foreach (array_reverse($segments) as $segment) {
            if ($segment->isOpen()) {
                $openSegment = $segment;
                break;
            }
        }

        if ($mappedStatus === DashboardPunchStatus::Working) {
            $targetSegment = $openSegment ?? ($segments !== [] ? $segments[array_key_last($segments)] : null);
            if ($targetSegment !== null) {
                $sinceFormatted = $targetSegment->startAt->setTimezone($displayTimezone)->format('H:i');
                $isRemote = $targetSegment->workLocation === WorkLocation::Remote;
            }
        } elseif ($mappedStatus === DashboardPunchStatus::OnBreak) {
            $breaks = $record->getPhysicalBreaks();
            if ($breaks === []) {
                $breaks = $record->getBreaks();
            }
            $openBreak = null;
            foreach (array_reverse($breaks) as $breakInterval) {
                if ($breakInterval->isOpen()) {
                    $openBreak = $breakInterval;
                    break;
                }
            }
            if ($openBreak !== null) {
                $sinceFormatted = $openBreak->startAt->setTimezone($displayTimezone)->format('H:i');
            }
            if ($openSegment !== null) {
                $isRemote = $openSegment->workLocation === WorkLocation::Remote;
            }
        }

        return new LiveStaffPresenceEntry(
            staffId: $record->getStaffIdString(),
            status: $mappedStatus,
            sinceFormatted: $sinceFormatted,
            isRemote: $isRemote,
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
