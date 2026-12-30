<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence;

use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\AbsenceRequests\AbsenceRequestsExportProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineAbsenceRequestsExportProvider implements AbsenceRequestsExportProviderInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function exportForFacility(
        FacilityId $facilityId,
        ?StaffId $staffId = null,
        ?string $fromDateIso = null,
        ?string $toDateIso = null,
    ): array {
        $facilityIdString = $facilityId->toString();
        $utc = new \DateTimeZone('UTC');
        $fromDate = $fromDateIso !== null ? new \DateTimeImmutable($fromDateIso.' 00:00:00', $utc) : null;
        $toDate = $toDateIso !== null ? new \DateTimeImmutable($toDateIso.' 00:00:00', $utc) : null;

        $absenceQb = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(AbsenceRequestEntity::class, 'a')
            ->where('a.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityIdString)
            ->orderBy('a.startDate', \SortDirection::Ascending)
            ->addOrderBy('a.createdAt', \SortDirection::Ascending);

        if ($staffId !== null) {
            $absenceQb->andWhere('a.staffId = :staffId')->setParameter('staffId', $staffId->toString());
        }
        if ($fromDate !== null) {
            $absenceQb->andWhere('a.endDate >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $absenceQb->andWhere('a.startDate <= :toDate')->setParameter('toDate', $toDate);
        }

        /** @var list<AbsenceRequestEntity> $absenceEntities */
        $absenceEntities = $absenceQb->getQuery()->getResult();

        $absenceRequests = [];
        foreach ($absenceEntities as $entity) {
            $absenceRequests[] = [
                'id' => $entity->getId(),
                'staff_id' => $entity->getStaffIdString(),
                'type' => $entity->getType()->value,
                'custom_code' => $entity->getCustomCode(),
                'custom_code_label' => $entity->getCustomCodeLabel(),
                'start_date' => $entity->getStartDateIso(),
                'end_date' => $entity->getEndDateIso(),
                'hourly_window' => $entity->getHourlyWindowFormatted(),
                'employee_note' => $entity->getEmployeeNote(),
                'status' => $entity->getStatus()->value,
                'quota_exceeded_at_submission' => $entity->isQuotaExceededAtSubmission(),
                'quota_warning_summary' => $entity->getQuotaWarningSummary(),
                'decided_by_display_name' => $entity->getDecidedByDisplayName(),
                'decision_reason' => $entity->getDecisionReason(),
                'decided_at' => $entity->getDecidedAt()?->format(\DateTimeInterface::ATOM),
                'cancellation_requested_at' => $entity->getCancellationRequestedAt()?->format(\DateTimeInterface::ATOM),
                'cancellation_reason' => $entity->getCancellationReason(),
                'cancellation_decided_by_display_name' => $entity->getCancellationDecidedByDisplayName(),
                'cancellation_decision_reason' => $entity->getCancellationDecisionReason(),
                'cancellation_decided_at' => $entity->getCancellationDecidedAt()?->format(\DateTimeInterface::ATOM),
                'recorded_by_management' => $entity->isRecordedByManagement(),
                'employee_confirmation_status' => $entity->getEmployeeConfirmationStatus()->value,
                'employee_confirmed_at' => $entity->getEmployeeConfirmedAt()?->format(\DateTimeInterface::ATOM),
                'employee_confirmation_note' => $entity->getEmployeeConfirmationNote(),
                'created_at' => $entity->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        $sickQb = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(SickLeaveRecordEntity::class, 's')
            ->where('s.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityIdString)
            ->orderBy('s.startDate', \SortDirection::Ascending)
            ->addOrderBy('s.createdAt', \SortDirection::Ascending);

        if ($staffId !== null) {
            $sickQb->andWhere('s.staffId = :staffId')->setParameter('staffId', $staffId->toString());
        }
        if ($fromDate !== null) {
            $sickQb->andWhere('s.endDate >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $sickQb->andWhere('s.startDate <= :toDate')->setParameter('toDate', $toDate);
        }

        /** @var list<SickLeaveRecordEntity> $sickEntities */
        $sickEntities = $sickQb->getQuery()->getResult();

        $sickLeaves = [];
        foreach ($sickEntities as $entity) {
            $sickLeaves[] = [
                'id' => $entity->getId(),
                'staff_id' => $entity->getStaffIdString(),
                'sick_leave_type' => $entity->getSickLeaveType()->value,
                'start_date' => $entity->getStartDateIso(),
                'end_date' => $entity->getEndDateIso(),
                'note' => $entity->getNote(),
                'source' => $entity->getSource(),
                'certificate_requested_at' => $entity->getCertificateRequestedAt()?->format(\DateTimeInterface::ATOM),
                'certificate_requested_by_display_name' => $entity->getCertificateRequestedByDisplayName(),
                'certificate_request_note' => $entity->getCertificateRequestNote(),
                'created_at' => $entity->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        $correctionQb = $this->entityManager->createQueryBuilder()
            ->select('c')
            ->from(TimeCorrectionRequestEntity::class, 'c')
            ->where('c.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityIdString)
            ->orderBy('c.workDate', \SortDirection::Ascending)
            ->addOrderBy('c.createdAt', \SortDirection::Ascending);

        if ($staffId !== null) {
            $correctionQb->andWhere('c.staffId = :staffId')->setParameter('staffId', $staffId->toString());
        }
        if ($fromDate !== null) {
            $correctionQb->andWhere('c.workDate >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $correctionQb->andWhere('c.workDate <= :toDate')->setParameter('toDate', $toDate);
        }

        /** @var list<TimeCorrectionRequestEntity> $correctionEntities */
        $correctionEntities = $correctionQb->getQuery()->getResult();

        $timeCorrectionRequests = [];
        foreach ($correctionEntities as $entity) {
            $timeCorrectionRequests[] = [
                'id' => $entity->getId(),
                'staff_id' => $entity->getStaffIdString(),
                'work_date' => $entity->getWorkDateIso(),
                'proposed_time_range' => $entity->getProposedTimeRangeFormatted(),
                'proposed_ends_next_day' => $entity->isProposedEndsNextDay(),
                'proposed_break_minutes' => $entity->getProposedBreakMinutes(),
                'reason' => $entity->getReason(),
                'status' => $entity->getStatus()->value,
                'decided_by_display_name' => $entity->getDecidedByDisplayName(),
                'decision_reason' => $entity->getDecisionReason(),
                'decided_at' => $entity->getDecidedAt()?->format(\DateTimeInterface::ATOM),
                'created_at' => $entity->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        $remoteWorkQb = $this->entityManager->createQueryBuilder()
            ->select('rw')
            ->from(RemoteWorkAuthorizationRequestEntity::class, 'rw')
            ->where('rw.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityIdString)
            ->orderBy('rw.createdAt', \SortDirection::Ascending);

        if ($staffId !== null) {
            $remoteWorkQb->andWhere('rw.staffId = :staffId')->setParameter('staffId', $staffId->toString());
        }
        if ($fromDate !== null) {
            $remoteWorkQb->andWhere('rw.createdAt >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $remoteWorkQb->andWhere('rw.createdAt <= :toDate')->setParameter('toDate', $toDate->modify('+1 day'));
        }

        /** @var list<RemoteWorkAuthorizationRequestEntity> $remoteWorkEntities */
        $remoteWorkEntities = $remoteWorkQb->getQuery()->getResult();

        $remoteWorkRequests = [];
        foreach ($remoteWorkEntities as $entity) {
            $remoteWorkRequests[] = [
                'id' => $entity->getId(),
                'staff_id' => $entity->getStaffIdString(),
                'status' => $entity->getStatus()->value,
                'reason' => $entity->getReason(),
                'decided_by_display_name' => $entity->getDecidedByDisplayName(),
                'decision_reason' => $entity->getDecisionReason(),
                'decided_at' => $entity->getDecidedAt()?->format(\DateTimeInterface::ATOM),
                'created_at' => $entity->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        $result = [
            'absence_requests' => $absenceRequests,
            'sick_leaves' => $sickLeaves,
            'time_correction_requests' => $timeCorrectionRequests,
            'remote_work_requests' => $remoteWorkRequests,
        ];

        if ($staffId === null) {
            /** @var list<AbsenceQuotaRuleEntity> $quotaEntities */
            $quotaEntities = $this->entityManager->getRepository(AbsenceQuotaRuleEntity::class)->findBy(
                ['facilityId' => $facilityIdString],
                ['name' => 'ASC'],
            );

            $quotaRules = [];
            foreach ($quotaEntities as $rule) {
                $quotaRules[] = [
                    'id' => $rule->getId(),
                    'name' => $rule->getName(),
                    'scope' => $rule->getScope(),
                    'target_area_id' => $rule->getTargetAreaId(),
                    'start_date' => $rule->getStartDateIso(),
                    'end_date' => $rule->getEndDateIso(),
                    'is_default_rule' => $rule->isDefaultRule(),
                    'max_per_area' => $rule->getMaxPerArea(),
                    'max_per_facility' => $rule->getMaxPerFacility(),
                    'is_active' => $rule->isActive(),
                    'created_at' => $rule->getCreatedAt()->format(\DateTimeInterface::ATOM),
                ];
            }

            $result['quota_rules'] = $quotaRules;
        }

        return $result;
    }
}
