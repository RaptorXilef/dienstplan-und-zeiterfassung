<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence;

use App\Contracts\TimeTracking\TimeTrackingExportProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTimeTrackingExportProvider implements TimeTrackingExportProviderInterface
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

        $recordsQb = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(TimeRecordEntity::class, 'r')
            ->where('r.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityIdString)
            ->orderBy('r.workDate', \SortDirection::Ascending)
            ->addOrderBy('r.staffId', \SortDirection::Ascending);

        if ($staffId !== null) {
            $recordsQb->andWhere('r.staffId = :staffId')->setParameter('staffId', $staffId->toString());
        }
        if ($fromDate !== null) {
            $recordsQb->andWhere('r.workDate >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $recordsQb->andWhere('r.workDate <= :toDate')->setParameter('toDate', $toDate);
        }

        /** @var list<TimeRecordEntity> $recordEntities */
        $recordEntities = $recordsQb->getQuery()->getResult();

        $timeRecords = [];
        /** @var array<string, array{staff_id: string, month: string, total_days: int, confirmed_days: int, disputed_days: int, pending_days: int, net_minutes: int}> $monthlyBuckets */
        $monthlyBuckets = [];

        foreach ($recordEntities as $entity) {
            $workDateIso = $entity->getWorkDateIso();
            $monthKey = substr($workDateIso, 0, 7);
            $bucketKey = $entity->getStaffIdString().':'.$monthKey;

            $monthlyBuckets[$bucketKey] ??= [
                'staff_id' => $entity->getStaffIdString(),
                'month' => $monthKey,
                'total_days' => 0,
                'confirmed_days' => 0,
                'disputed_days' => 0,
                'pending_days' => 0,
                'net_minutes' => 0,
            ];

            ++$monthlyBuckets[$bucketKey]['total_days'];
            $monthlyBuckets[$bucketKey]['net_minutes'] += $entity->getNetMinutes();
            $confirmationStatus = $entity->getConfirmationStatus();
            match ($confirmationStatus) {
                TimeEntryConfirmationStatus::ConfirmedByEmployee => ++$monthlyBuckets[$bucketKey]['confirmed_days'],
                TimeEntryConfirmationStatus::DisputedByEmployee => ++$monthlyBuckets[$bucketKey]['disputed_days'],
                TimeEntryConfirmationStatus::PendingEmployeeConfirmation,
                TimeEntryConfirmationStatus::NotModified => ++$monthlyBuckets[$bucketKey]['pending_days'],
            };

            $segments = $entity->getSegments();
            $hasRemoteWork = false;
            $remoteWorkMinutes = 0;
            foreach ($segments as $segment) {
                if ($segment->workLocation->isRemote()) {
                    $hasRemoteWork = true;
                    $remoteWorkMinutes += $segment->durationMinutes();
                }
            }

            $timeRecords[] = [
                'id' => $entity->getId(),
                'staff_id' => $entity->getStaffIdString(),
                'work_date' => $workDateIso,
                'status' => $entity->getStatus()->value,
                'segments' => array_map(static fn (TimeInterval $interval): array => $interval->toArray(), $segments),
                'breaks' => array_map(static fn (TimeInterval $interval): array => $interval->toArray(), $entity->getBreaks()),
                'physical_segments' => array_map(static fn (TimeInterval $interval): array => $interval->toArray(), $entity->getPhysicalSegments()),
                'physical_breaks' => array_map(static fn (TimeInterval $interval): array => $interval->toArray(), $entity->getPhysicalBreaks()),
                'has_remote_work' => $hasRemoteWork,
                'remote_work_minutes' => $remoteWorkMinutes,
                'stamped_break_minutes' => $entity->getStampedBreakMinutes(),
                'raw_stamped_break_minutes' => $entity->getRawStampedBreakMinutes(),
                'applied_break_grace_minutes' => $entity->getAppliedBreakGraceMinutes(),
                'effective_break_minutes' => $entity->getEffectiveBreakMinutes(),
                'gross_minutes' => $entity->getGrossMinutes(),
                'net_minutes' => $entity->getNetMinutes(),
                'planned_shift_summary' => $entity->getPlannedShiftSummary(),
                'billing_start_choice' => $entity->getBillingStartChoice(),
                'billing_end_choice' => $entity->getBillingEndChoice(),
                'spontaneous_overtime_without_break' => $entity->isSpontaneousOvertimeWithoutBreak(),
                'spontaneous_overtime_reason' => $entity->getSpontaneousOvertimeReason(),
                'spontaneous_overtime_minutes' => $entity->getSpontaneousOvertimeMinutes(),
                'early_start_reason' => $entity->getEarlyStartReason(),
                'early_start_minutes' => $entity->getEarlyStartMinutes(),
                'statutory_break_warning_triggered' => $entity->isStatutoryBreakWarningTriggered(),
                'was_retroactively_edited' => $entity->wasRetroactivelyEdited(),
                'confirmation_status' => $confirmationStatus->value,
                'employee_dispute_note' => $entity->getEmployeeDisputeNote(),
                'confirmed_at' => $entity->getConfirmedAt()?->format(\DateTimeInterface::ATOM),
                'created_at' => $entity->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'updated_at' => $entity->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        $revisionsQb = $this->entityManager->createQueryBuilder()
            ->select('rev')
            ->from(TimeRecordRevisionEntity::class, 'rev')
            ->where('rev.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityIdString)
            ->orderBy('rev.workDate', \SortDirection::Ascending)
            ->addOrderBy('rev.editedAt', \SortDirection::Ascending);

        if ($staffId !== null) {
            $revisionsQb->andWhere('rev.staffId = :staffId')->setParameter('staffId', $staffId->toString());
        }
        if ($fromDate !== null) {
            $revisionsQb->andWhere('rev.workDate >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $revisionsQb->andWhere('rev.workDate <= :toDate')->setParameter('toDate', $toDate);
        }

        /** @var list<TimeRecordRevisionEntity> $revisionEntities */
        $revisionEntities = $revisionsQb->getQuery()->getResult();

        $revisions = [];
        foreach ($revisionEntities as $revision) {
            $revisions[] = [
                'id' => $revision->getId(),
                'time_record_id' => $revision->getTimeRecordId(),
                'staff_id' => $revision->getStaffId()->toString(),
                'work_date' => $revision->getWorkDate()->format('Y-m-d'),
                'revision_type' => $revision->getRevisionType(),
                'edited_by_display_name' => $revision->getEditedByDisplayName(),
                'edited_at' => $revision->getEditedAt()->format(\DateTimeInterface::ATOM),
                'reason' => $revision->getReason(),
                'previous_snapshot' => $revision->getPreviousSnapshotJson(),
                'new_snapshot' => $revision->getNewSnapshotJson(),
                'employee_decision' => $revision->getEmployeeDecision(),
                'employee_decision_note' => $revision->getEmployeeDecisionNote(),
                'employee_decided_at' => $revision->getEmployeeDecidedAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        ksort($monthlyBuckets);

        return [
            'time_records' => $timeRecords,
            'revisions' => $revisions,
            'monthly_confirmations' => array_values($monthlyBuckets),
        ];
    }
}
