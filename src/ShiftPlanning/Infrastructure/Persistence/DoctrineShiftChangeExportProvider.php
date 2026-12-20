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
            ->orderBy('p.workDate', 'ASC')
            ->addOrderBy('p.createdAt', 'ASC');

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
