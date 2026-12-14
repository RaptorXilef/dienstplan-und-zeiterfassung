<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardProviderInterface;
use App\Contracts\AbsenceRequests\AbsenceRequestsDashboardSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class DoctrineAbsenceRequestsDashboardProvider implements AbsenceRequestsDashboardProviderInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private TimeCorrectionRequestRepositoryInterface $timeCorrectionRequestRepository,
    ) {
    }

    public function summarizeForFacility(
        FacilityId $facilityId,
        ?StaffId $forEmployeeStaffId,
        bool $includeManagementMetrics,
    ): AbsenceRequestsDashboardSummary {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null || $facility->storageMode !== FacilityStorageMode::Database) {
            return AbsenceRequestsDashboardSummary::empty();
        }

        $employeePendingAbsence = 0;
        $employeePendingTimeCorrection = 0;

        if ($forEmployeeStaffId !== null) {
            foreach ($this->absenceRequestRepository->findByFacilityAndStaff($facilityId, $forEmployeeStaffId) as $request) {
                if ($request->getStatus() === AbsenceRequestStatus::Pending) {
                    ++$employeePendingAbsence;
                }
            }

            foreach ($this->timeCorrectionRequestRepository->findByFacilityAndStaff($facilityId, $forEmployeeStaffId) as $request) {
                if ($request->getStatus() === TimeCorrectionRequestStatus::Pending) {
                    ++$employeePendingTimeCorrection;
                }
            }
        }

        $managementPendingAbsence = 0;
        $managementPendingTimeCorrection = 0;

        if ($includeManagementMetrics) {
            foreach ($this->absenceRequestRepository->findByFacility($facilityId) as $request) {
                if ($request->getStatus() === AbsenceRequestStatus::Pending) {
                    ++$managementPendingAbsence;
                }
            }

            foreach ($this->timeCorrectionRequestRepository->findByFacility($facilityId) as $request) {
                if ($request->getStatus() === TimeCorrectionRequestStatus::Pending) {
                    ++$managementPendingTimeCorrection;
                }
            }
        }

        return new AbsenceRequestsDashboardSummary(
            employeePendingAbsenceRequestsCount: $employeePendingAbsence,
            employeePendingTimeCorrectionRequestsCount: $employeePendingTimeCorrection,
            managementPendingAbsenceRequestsCount: $managementPendingAbsence,
            managementPendingTimeCorrectionRequestsCount: $managementPendingTimeCorrection,
        );
    }
}
