<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Persistence;

use App\Contracts\ShiftPlanning\ShiftChangeExportProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineShiftChangeExportProvider implements ShiftChangeExportProviderInterface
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

        $qb = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(ShiftChangeProposalEntity::class, 'p')
            ->where('p.facilityId = :facilityId')
            ->setParameter('facilityId', $facilityIdString)
            ->orderBy('p.workDate', \SortDirection::Ascending)
            ->addOrderBy('p.createdAt', \SortDirection::Ascending);

        if ($staffId !== null) {
            $qb->andWhere('p.initiatorStaffId = :staffId OR p.partnerStaffId = :staffId')
                ->setParameter('staffId', $staffId->toString());
        }
        if ($fromDate !== null) {
            $qb->andWhere('p.workDate >= :fromDate')->setParameter('fromDate', $fromDate);
        }
        if ($toDate !== null) {
            $qb->andWhere('p.workDate <= :toDate')->setParameter('toDate', $toDate);
        }

        /** @var list<ShiftChangeProposalEntity> $entities */
        $entities = $qb->getQuery()->getResult();
        $targetStaffIdString = $staffId?->toString();

        $swaps = [];
        foreach ($entities as $entity) {
            $initBlock1 = $entity->getInitiatorProposedBlock1();
            $initBlock2 = $entity->getInitiatorProposedBlock2();
            $partnerBlock1 = $entity->getPartnerProposedBlock1();
            $partnerBlock2 = $entity->getPartnerProposedBlock2();

            $formatBlock = static fn (int $sh, int $sm, int $eh, int $em): string => sprintf('%02d:%02d-%02d:%02d', $sh, $sm, $eh, $em);
            $initiatorProposedBlocks = [$formatBlock($initBlock1->startHour, $initBlock1->startMinute, $initBlock1->endHour, $initBlock1->endMinute)];
            if ($initBlock2 !== null) {
                $initiatorProposedBlocks[] = $formatBlock($initBlock2->startHour, $initBlock2->startMinute, $initBlock2->endHour, $initBlock2->endMinute);
            }
            $partnerProposedBlocks = [];
            if ($partnerBlock1 !== null) {
                $partnerProposedBlocks[] = $formatBlock($partnerBlock1->startHour, $partnerBlock1->startMinute, $partnerBlock1->endHour, $partnerBlock1->endMinute);
            }
            if ($partnerBlock2 !== null) {
                $partnerProposedBlocks[] = $formatBlock($partnerBlock2->startHour, $partnerBlock2->startMinute, $partnerBlock2->endHour, $partnerBlock2->endMinute);
            }

            if ($targetStaffIdString !== null) {
                $isInitiator = $entity->getInitiatorStaffIdString() === $targetStaffIdString;
                $swaps[] = [
                    'id' => $entity->getId(),
                    'work_date' => $entity->getWorkDateIso(),
                    'partner_work_date' => $entity->getPartnerWorkDateIso(),
                    'type' => $entity->getType()->value,
                    'status' => $entity->getStatus()->value,
                    'role_in_proposal' => $isInitiator ? 'initiator' : 'partner',
                    'own_original_summary' => $isInitiator ? $entity->getInitiatorOriginalSummary() : $entity->getPartnerOriginalSummary(),
                    'own_proposed_blocks' => $isInitiator ? $initiatorProposedBlocks : $partnerProposedBlocks,
                    'own_original_duration_minutes' => $isInitiator ? $entity->getInitiatorOriginalDurationMinutes() : $entity->getPartnerOriginalDurationMinutes(),
                    'time_adjustment_requested' => $entity->hasTimeAdjustmentRequested(),
                    'own_proposed_start_time' => $isInitiator ? $entity->getProposedInitiatorStartTime() : $entity->getProposedPartnerStartTime(),
                    'own_proposed_end_time' => $isInitiator ? $entity->getProposedInitiatorEndTime() : $entity->getProposedPartnerEndTime(),
                    'reason' => $entity->getReason(),
                    'decision_reason' => $entity->getDecisionReason(),
                    'decided_at' => $entity->getDecidedAt()?->format(\DateTimeInterface::ATOM),
                    'created_at' => $entity->getCreatedAt()->format(\DateTimeInterface::ATOM),
                ];

                continue;
            }

            $swaps[] = [
                'id' => $entity->getId(),
                'work_date' => $entity->getWorkDateIso(),
                'partner_work_date' => $entity->getPartnerWorkDateIso(),
                'type' => $entity->getType()->value,
                'status' => $entity->getStatus()->value,
                'initiator_staff_id' => $entity->getInitiatorStaffIdString(),
                'partner_staff_id' => $entity->getPartnerStaffIdString(),
                'initiator_original_summary' => $entity->getInitiatorOriginalSummary(),
                'partner_original_summary' => $entity->getPartnerOriginalSummary(),
                'initiator_proposed_blocks' => $initiatorProposedBlocks,
                'partner_proposed_blocks' => $partnerProposedBlocks,
                'time_adjustment_requested' => $entity->hasTimeAdjustmentRequested(),
                'initiator_original_duration_minutes' => $entity->getInitiatorOriginalDurationMinutes(),
                'partner_original_duration_minutes' => $entity->getPartnerOriginalDurationMinutes(),
                'proposed_initiator_start_time' => $entity->getProposedInitiatorStartTime(),
                'proposed_initiator_end_time' => $entity->getProposedInitiatorEndTime(),
                'proposed_partner_start_time' => $entity->getProposedPartnerStartTime(),
                'proposed_partner_end_time' => $entity->getProposedPartnerEndTime(),
                'reason' => $entity->getReason(),
                'approved_by_display_name' => $entity->getApprovedByDisplayName(),
                'decision_reason' => $entity->getDecisionReason(),
                'decided_at' => $entity->getDecidedAt()?->format(\DateTimeInterface::ATOM),
                'created_at' => $entity->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ];
        }

        return $swaps;
    }
}
