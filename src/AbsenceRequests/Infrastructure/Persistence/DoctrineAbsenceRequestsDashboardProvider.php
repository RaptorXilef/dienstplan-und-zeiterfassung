<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardProviderInterface;
use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardSummary;
use App\Contracts\AbsenceRequests\DashboardEmployeeRequestItem;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class DoctrineAbsenceRequestsDashboardProvider implements AbsenceRequestsDashboardProviderInterface
{
    private const int RECENT_DECIDED_WINDOW_DAYS = 14;
    private const int MAX_ITEMS_PER_BUCKET = 5;

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private TimeCorrectionRequestRepositoryInterface $timeCorrectionRequestRepository,
        private ?RemoteWorkRequestRepositoryInterface $remoteWorkRequestRepository = null,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function summarizeForFacility(
        FacilityId $facilityId,
        ?StaffId $forEmployeeStaffId,
        bool $includeManagementMetrics,
        ?\DateTimeImmutable $referenceDate = null,
    ): AbsenceRequestsDashboardSummary {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return AbsenceRequestsDashboardSummary::empty();
        }

        $today = ($referenceDate ?? $this->clock?->today() ?? new \DateTimeImmutable('today'))->setTime(0, 0, 0);
        $decidedCutoff = $today->modify(sprintf('-%d days', self::RECENT_DECIDED_WINDOW_DAYS));

        $employeePendingAbsence = 0;
        $employeePendingAbsenceConfirmations = 0;
        $employeePendingTimeCorrection = 0;
        $employeePendingRemoteWork = 0;
        /** @var list<DashboardEmployeeRequestItem> $openItems */
        $openItems = [];
        /** @var list<DashboardEmployeeRequestItem> $recentDecidedItems */
        $recentDecidedItems = [];
        $managementPendingAbsence = 0;
        $managementPendingTimeCorrection = 0;

        $forEmployeeStaffIdStr = $forEmployeeStaffId?->toString();

        $absenceRequests = $includeManagementMetrics
            ? $this->absenceRequestRepository->findByFacility($facilityId)
            : ($forEmployeeStaffId !== null ? $this->absenceRequestRepository->findByFacilityAndStaff($facilityId, $forEmployeeStaffId) : []);

        foreach ($absenceRequests as $request) {
            $status = $request->getStatus();
            if ($includeManagementMetrics && $status === AbsenceRequestStatus::Pending) {
                ++$managementPendingAbsence;
            }
            if ($forEmployeeStaffIdStr === null || $request->getStaffIdString() !== $forEmployeeStaffIdStr) {
                continue;
            }

            if (
                $request->isRecordedByManagement()
                && $status === AbsenceRequestStatus::Approved
                && $request->getEmployeeConfirmationStatus() === AbsenceEmployeeConfirmationStatus::Pending
            ) {
                ++$employeePendingAbsenceConfirmations;
            }

            $dateLabel = self::formatDateRange($request->getStartDate(), $request->getEndDate());
            if ($status === AbsenceRequestStatus::Pending) {
                ++$employeePendingAbsence;
                $openItems[] = new DashboardEmployeeRequestItem(
                    kind: 'absence',
                    typeLabel: $request->getEffectiveLabel(),
                    dateLabel: $dateLabel,
                    statusKey: 'open',
                    statusLabel: 'Offen',
                    sortTimestampIso: $request->getCreatedAt()->format(\DateTimeInterface::ATOM),
                );
            } elseif ($status === AbsenceRequestStatus::CancellationRequested) {
                $openItems[] = new DashboardEmployeeRequestItem(
                    kind: 'absence',
                    typeLabel: $request->getEffectiveLabel(),
                    dateLabel: $dateLabel,
                    statusKey: 'cancellation_requested',
                    statusLabel: 'Stornierung angefragt',
                    sortTimestampIso: ($request->getCancellationRequestedAt() ?? $request->getCreatedAt())->format(\DateTimeInterface::ATOM),
                );
            } elseif (
                ($status === AbsenceRequestStatus::Approved || $status === AbsenceRequestStatus::Rejected)
                && $request->getDecidedAt() !== null
                && $request->getDecidedAt() >= $decidedCutoff
            ) {
                $recentDecidedItems[] = new DashboardEmployeeRequestItem(
                    kind: 'absence',
                    typeLabel: $request->getEffectiveLabel(),
                    dateLabel: $dateLabel,
                    statusKey: $status === AbsenceRequestStatus::Approved ? 'approved' : 'rejected',
                    statusLabel: $status === AbsenceRequestStatus::Approved ? 'Bewilligt' : 'Abgelehnt',
                    sortTimestampIso: $request->getDecidedAt()->format(\DateTimeInterface::ATOM),
                );
            }
        }

        $timeCorrectionRequests = $includeManagementMetrics
            ? $this->timeCorrectionRequestRepository->findByFacility($facilityId)
            : ($forEmployeeStaffId !== null ? $this->timeCorrectionRequestRepository->findByFacilityAndStaff($facilityId, $forEmployeeStaffId) : []);

        foreach ($timeCorrectionRequests as $request) {
            $status = $request->getStatus();
            if ($includeManagementMetrics && $status === TimeCorrectionRequestStatus::Pending) {
                ++$managementPendingTimeCorrection;
            }
            if ($forEmployeeStaffIdStr === null || $request->getStaffIdString() !== $forEmployeeStaffIdStr) {
                continue;
            }

            $dateLabel = $request->getWorkDate()->format('d.m.Y');
            if ($status === TimeCorrectionRequestStatus::Pending) {
                ++$employeePendingTimeCorrection;
                $openItems[] = new DashboardEmployeeRequestItem(
                    kind: 'time_correction',
                    typeLabel: 'Zeitkorrektur',
                    dateLabel: $dateLabel,
                    statusKey: 'open',
                    statusLabel: 'Offen',
                    sortTimestampIso: $request->getCreatedAt()->format(\DateTimeInterface::ATOM),
                );
            } elseif (
                $request->getDecidedAt() !== null
                && $request->getDecidedAt() >= $decidedCutoff
            ) {
                $recentDecidedItems[] = new DashboardEmployeeRequestItem(
                    kind: 'time_correction',
                    typeLabel: 'Zeitkorrektur',
                    dateLabel: $dateLabel,
                    statusKey: $status === TimeCorrectionRequestStatus::Approved ? 'approved' : 'rejected',
                    statusLabel: $status === TimeCorrectionRequestStatus::Approved ? 'Bewilligt' : 'Abgelehnt',
                    sortTimestampIso: $request->getDecidedAt()->format(\DateTimeInterface::ATOM),
                );
            }
        }

        if ($forEmployeeStaffId !== null && $this->remoteWorkRequestRepository !== null) {
            foreach ($this->remoteWorkRequestRepository->findByFacilityAndStaff($facilityId, $forEmployeeStaffId) as $request) {
                $status = $request->getStatus();
                $dateLabel = $request->getCreatedAt()->format('d.m.Y');
                if ($status === RemoteWorkRequestStatus::Pending) {
                    ++$employeePendingRemoteWork;
                    $openItems[] = new DashboardEmployeeRequestItem(
                        kind: 'remote_work',
                        typeLabel: 'Homeoffice-Freigabe',
                        dateLabel: $dateLabel,
                        statusKey: 'open',
                        statusLabel: 'Offen',
                        sortTimestampIso: $request->getCreatedAt()->format(\DateTimeInterface::ATOM),
                    );
                } elseif (
                    $request->getDecidedAt() !== null
                    && $request->getDecidedAt() >= $decidedCutoff
                ) {
                    $recentDecidedItems[] = new DashboardEmployeeRequestItem(
                        kind: 'remote_work',
                        typeLabel: 'Homeoffice-Freigabe',
                        dateLabel: $dateLabel,
                        statusKey: $status === RemoteWorkRequestStatus::Approved ? 'approved' : 'rejected',
                        statusLabel: $status === RemoteWorkRequestStatus::Approved ? 'Bewilligt' : 'Abgelehnt',
                        sortTimestampIso: $request->getDecidedAt()->format(\DateTimeInterface::ATOM),
                    );
                }
            }
        }

        if ($forEmployeeStaffId !== null) {
            usort(
                $openItems,
                static fn (DashboardEmployeeRequestItem $a, DashboardEmployeeRequestItem $b): int => strcmp($b->sortTimestampIso, $a->sortTimestampIso),
            );
            usort(
                $recentDecidedItems,
                static fn (DashboardEmployeeRequestItem $a, DashboardEmployeeRequestItem $b): int => strcmp($b->sortTimestampIso, $a->sortTimestampIso),
            );

            $openItems = array_slice($openItems, 0, self::MAX_ITEMS_PER_BUCKET);
            $recentDecidedItems = array_slice($recentDecidedItems, 0, self::MAX_ITEMS_PER_BUCKET);
        }

        return new AbsenceRequestsDashboardSummary(
            employeePendingAbsenceRequestsCount: $employeePendingAbsence,
            employeePendingTimeCorrectionRequestsCount: $employeePendingTimeCorrection,
            managementPendingAbsenceRequestsCount: $managementPendingAbsence,
            managementPendingTimeCorrectionRequestsCount: $managementPendingTimeCorrection,
            employeePendingRemoteWorkRequestsCount: $employeePendingRemoteWork,
            employeeOpenRequests: $openItems,
            employeeRecentDecidedRequests: $recentDecidedItems,
            employeePendingAbsenceConfirmationsCount: $employeePendingAbsenceConfirmations,
        );
    }

    private static function formatDateRange(\DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $start->format('d.m.Y');
        }

        if ($start->format('Y') === $end->format('Y')) {
            return sprintf('%s-%s', $start->format('d.m.'), $end->format('d.m.Y'));
        }

        return sprintf('%s-%s', $start->format('d.m.Y'), $end->format('d.m.Y'));
    }
}
